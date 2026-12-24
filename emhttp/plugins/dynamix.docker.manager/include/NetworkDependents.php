<?PHP
/* Copyright 2005-2025, Lime Technology
 * Copyright 2012-2025, Bergware International.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 */
?>
<?
// Containers that use the network of another container (Network "container:<name>").
//
// Such a container joins the network namespace of its parent once, when it starts. When the parent restarts, Docker gives
// the parent a new namespace and leaves the dependent in the old one, which has only loopback. The ID of the parent stays
// the same, so comparing IDs does not show it; comparing the namespaces of the two processes on the host does.

class NetworkDependents {
	// Network namespace of a process, like "net:[4026532621]"; empty when the process has ended.
	private static function networkNamespace($pid) {
		return $pid > 0 ? (string)@readlink("/proc/$pid/ns/net") : '';
	}

	// The part of "docker inspect" that is used here
	public static function summary($info) {
		$state = $info['State'];
		$mode  = $info['HostConfig']['NetworkMode'] ?? '';
		return [
			'Name'        => ltrim($info['Name'],'/'),
			'Parent'      => strncmp($mode,'container:',10) ? '' : substr($mode,10),
			// a container that waits for its next automatic restart is "Running" without a process
			'Up'          => !empty($state['Running']) && !empty($state['Pid']),
			'Paused'      => !empty($state['Paused']),
			'Pid'         => (int)($state['Pid'] ?? 0),
			'Health'      => $state['Health']['Status'] ?? 'none',
			'StartedAt'   => $state['StartedAt'] ?? '',
			'FinishedAt'  => $state['FinishedAt'] ?? '',
			'StopTimeout' => $info['Config']['StopTimeout'] ?? null
		];
	}

	// ID of the container whose network $id uses; empty when it uses none, or when that container no longer exists.
	// Docker stores the ID, or the name when the parent did not exist yet at the time the dependent was created.
	public static function parentOf($id, $list) {
		$parent = $list[$id]['Parent'] ?? '';
		if ($parent === '' || isset($list[$parent])) return $parent;
		foreach ($list as $key => $ct) if ($ct['Name'] === $parent) return $key;
		return '';
	}

	// Running containers that lost their network, as [ID => ID of the container that took the network with it].
	// In a chain (vpn <- proxy <- app) that is the container above the first broken link: vpn, for both proxy and app.
	// The network belongs to the top of the chain, so app keeps it when only proxy stops.
	// $list is [full ID => summary()].
	public static function lost($list) {
		$lost = [];
		$host = self::networkNamespace(getmypid());
		foreach ($list as $id => $ct) {
			if (!$ct['Up']) continue;
			$seen = [];
			for ($top = $id; !isset($seen[$top]) && ($parent = static::parentOf($top,$list)) !== ''; $top = $parent) $seen[$top] = true;
			$own = self::networkNamespace($ct['Pid']);
			// the network of the host stays when a container that shares it stops
			if ($own === '' || $own === $host || ($list[$top]['Up'] && $own === self::networkNamespace($list[$top]['Pid']))) continue;
			$seen = [];
			for ($child = $id; !isset($seen[$child]) && ($parent = static::parentOf($child,$list)) !== ''; $child = $parent) {
				$seen[$child] = true;
				if ($list[$parent]['Up']) {
					$old = self::networkNamespace($list[$child]['Pid']);
					$new = self::networkNamespace($list[$parent]['Pid']);
					// one of them ended just now: not known
					if ($old === '' || $new === '') break;
					if ($old === $new) continue;
				}
				$lost[$id] = $parent;
				break;
			}
		}
		return $lost;
	}
}
?>
