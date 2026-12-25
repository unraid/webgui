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

	// Same lock file as the rebuild of dependents after their parent was recreated: one of the two at a time.
	public static function lock() {
		$lock = fopen('/var/run/dockerman-netdep.lock','ce');
		if ($lock) flock($lock,LOCK_EX);
		return $lock;
	}

	// Details of a container: false when it does not exist, null when Docker did not answer or answered with an error.
	// The last two are not the same: a container that Docker says nothing about can still need its network back.
	public static function inspect(DockerClient $client, $id) {
		$info = $client->getDockerJSON("/containers/$id/json",'GET',$code);
		if ($code === true && !empty($info['Id'])) return $info;
		return $code === 'No such container' ? false : null;
	}

	// [full ID => summary()] of the running containers that use the network of another container, and of the containers they use.
	// null when Docker did not answer: that is not known, and not the same as "there are none".
	public static function load($client) {
		// Docker does not always answer: ask three times
		for ($try = 1; ($list = self::read($client)) === null && $try < 3; $try++) sleep(1);
		if ($list === null) my_logger('Docker did not answer which containers use the network of another container','docker');
		return $list;
	}

	// The list for load(), or null when Docker did not answer one of the questions
	private static function read(DockerClient $client) {
		$list = $queue = [];
		$complete = false;
		// an answer that breaks off looks like an empty list
		$containers = $client->getDockerJSON('/containers/json','GET',$code,function($line) use (&$complete) {
			if (is_array(json_decode($line,true))) $complete = true;
		});
		if ($code !== true || !$complete) return null;
		foreach ($containers as $ct) {
			if (strncmp($ct['HostConfig']['NetworkMode'] ?? '','container:',10) == 0) $queue[] = $ct['Id'];
		}
		while ($queue) {
			$info = self::inspect($client,array_shift($queue));
			if ($info === null) return null;
			// removed meanwhile, or already in the list
			if (!$info || isset($list[$info['Id']])) continue;
			$list[$info['Id']] = $ct = static::summary($info);
			if ($ct['Parent'] !== '') $queue[] = $ct['Parent'];
		}
		return $list;
	}

	// Running, not paused containers that use the network of $parent directly and lost it, as [ID => name]
	public static function waiting($parent, $list) {
		$names = [];
		foreach (static::lost($list) as $id => $by) {
			if ($by === $parent && static::parentOf($id,$list) === $parent && !$list[$id]['Paused']) $names[$id] = $list[$id]['Name'];
		}
		return $names;
	}

	// Restart the running containers that lost the network of $parent, one after another, so each joins the new one.
	// $parent is a full ID. $ready($summary of the parent, $id of the dependent, $summary of the dependent) decides just before
	// each restart whether it is the time for it; when not, the others are left too.
	// With $chain also those that use the network of a restarted dependent.
	// Returns [ID => ['Name', 'Error' => why it was not reconnected, empty when it was, 'Started' => whether Docker started it,
	// 'FinishedAt' => when it stopped, empty when not known, null when Docker was not asked to restart it]].
	// $unknown becomes true when Docker did not say which containers there are, so some can be left without a network.
	public static function restart(DockerClient $client, $parent, $ready, $chain=true, &$unknown=false) {
		$result = [];
		$tried  = [];
		while (true) {
			// look again before every restart: the previous one can have taken a while, and something else can have acted
			$lock = self::lock();
			$list = static::load($client);
			if ($list === null) {
				$unknown = true;
				break;
			}
			$todo = array_diff_key(static::waiting($parent,$list),$tried);
			if (!$todo) break;
			$id   = array_key_first($todo);
			if (!$ready($list[$parent],$id,$list[$id])) break;
			$name = $todo[$id];
			$tried[$id] = true;
			my_logger("restarting $name: {$list[$parent]['Name']}, whose network it uses, restarted and left it without a network",'docker');
			$code = $client->restartContainer($id,self::stopTimeout($list[$id]),$sent);
			$info = self::inspect($client,$id);
			$error = '';
			if (!$info) {
				// nothing known about it: go by the answer to the restart
				$error = $code === true ? '' : (is_string($code) ? $code : 'no answer from Docker');
			} elseif (empty($info['State']['Running'])) {
				$error = ($info['State']['Error'] ?? '') ?: (is_string($code) ? $code : 'not running');
			} elseif ($code !== true && (($list = static::load($client)) === null || isset(static::lost($list)[$id]))) {
				// it runs, but as far as known was never restarted
				$error = is_string($code) ? $code : 'not restarted';
			}
			if ($error) my_logger("$name was not reconnected: $error",'docker');
			$result[$id] = ['Name' => $name, 'Error' => $error, 'Started' => $code === true, 'FinishedAt' => $sent ? ($info['State']['FinishedAt'] ?? '') : null];
			unset($lock);
			if ($chain && !$error) $result += static::restart($client,$id,$ready,true,$unknown);
		}
		return $result;
	}

	// Seconds a container gets to stop: its own value (docker run --stop-timeout), otherwise the one of the Docker settings
	public static function stopTimeout($ct) {
		global $dockercfg;
		$default = _var($dockercfg,'DOCKER_TIMEOUT');
		return $ct['StopTimeout'] ?? (is_numeric($default) ? (int)$default : 10);
	}

	// After Start or Restart of containers (names or short IDs) in the GUI. Returns true, or a message for the user.
	public static function follow($client, $containers) {
		$list = static::load($client);
		$unknown = $list === null;
		$result = [];
		foreach (array_unique(static::lost($list ?? [])) as $parent) {
			if (!in_array($list[$parent]['Name'],$containers) && !in_array(substr($parent,0,12),$containers)) continue;
			$result += static::restart($client,$parent,fn($ct) => $ct['Up'],true,$unknown);
		}
		$failed = array_column(array_filter($result,fn($ct) => $ct['Error']),'Name');
		if ($failed) return sprintf(_('These containers use the network of another container and could not be restarted: %s. See their logs, then restart them.'),implode(', ',$failed));
		return $unknown ? _('Docker did not say which containers use the network of another container. Restart those that this page shows as "No network".') : true;
	}
}
?>
