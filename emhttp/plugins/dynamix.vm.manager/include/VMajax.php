<?PHP
/* Copyright 2005-2023, Lime Technology
 * Copyright 2012-2023, Bergware International.
 * Copyright 2015-2021, Derek Macias, Eric Schultz, Jon Panozzo.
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
$docroot ??= ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');
require_once "$docroot/webGui/include/Helpers.php";
require_once "$docroot/plugins/dynamix.vm.manager/include/libvirt_helpers.php";

// add translations
$_SERVER['REQUEST_URI'] = 'vms';
require_once "$docroot/webGui/include/Translations.php";

$domain_system_path = $domain_cfg['IMAGE_FILE'] ?? "/mnt/user/system/";
if (is_file($domain_system_path)) $domain_system_path = pathinfo($domain_system_path,PATHINFO_DIRNAME)."/";

function requireLibvirt() {
	global $lv;
	// Make sure libvirt is connected to qemu
	if (!isset($lv) || !$lv->enabled()) {
		header('Content-Type: application/json');
		die(json_encode(['error' => 'failed to connect to the hypervisor']));
	}
}

function scan($line, $text) {
	return stripos($line,$text)!==false;
}

function embed(&$bootcfg, $env, $key, $value) {
	if ($env === 'syslinux') {
		$size = count($bootcfg);
		$make = false;
		$new = strlen($value) ? "$key=$value" : false;
		$i = 0;
		while ($i < $size) {
			// find sections and exclude safemode
			if (scan($bootcfg[$i],'label ') && !scan($bootcfg[$i],'safe mode') && !scan($bootcfg[$i],'safemode')) {
				$n = $i + 1;
				// find the current requested setting
				while (!scan($bootcfg[$n],'label ') && $n < $size) {
					if (scan($bootcfg[$n],'append ')) {
						$cmd = preg_split('/\s+/',trim($bootcfg[$n]));
						// replace the existing setting
						for ($c = 1; $c < count($cmd); $c++) if (scan($cmd[$c],$key)) {$make |= ($cmd[$c]!=$new); $cmd[$c] = $new; break;}
						// or insert the new setting
						if ($c==count($cmd) && $new) {array_splice($cmd,-1,0,$new); $make = true;}
						$bootcfg[$n] = '  '.str_replace('  ',' ',implode(' ',$cmd));
					}
					$n++;
				}
				$i = $n - 1;
			}
			$i++;
		}
	} elseif ($env === 'grub') {
		$size = count($bootcfg);
		$make = false;
		$new = strlen($value) ? "$key=$value" : false;
		$i = 0;
		while ($i < $size) {
			// find sections and exclude safemode/memtest
			if (scan($bootcfg[$i],'menuentry ') && !scan($bootcfg[$i],'safe mode') && !scan($bootcfg[$i],'safemode') && !scan($bootcfg[$i],'memtest')) {
				$n = $i + 1;
				// find the current requested setting
				while (!scan($bootcfg[$n],'menuentry ') && $n < $size) {
					if (scan($bootcfg[$n],'linux ')) {
						$cmd = preg_split('/\s+/',trim($bootcfg[$n]));
						// replace the existing setting
						for ($c = 1; $c < count($cmd); $c++) if (scan($cmd[$c],$key)) {$make |= ($cmd[$c]!=$new); $cmd[$c] = $new; break;}
						// or insert the new setting
						if ($c == count($cmd) && $new) {
							$cmd[] = $new;
							$make = true;
						}
						$bootcfg[$n] = '  ' . str_replace('  ', ' ', implode(' ', $cmd));
					}
					$n++;
				}
				$i = $n - 1;
			}
			$i++;
		}
	}
	return $make;
}

$arrSizePrefix = [0 => '', 1 => 'K', 2 => 'M', 3 => 'G', 4 => 'T', 5 => 'P'];
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$request       = $requestMethod === 'POST' ? $_POST : $_GET;
$action        = unscript(_var($request,'action'));
$uuid          = unscript(_var($request,'uuid'));
$arrResponse   = [];

function vm_storage_path_allowed($path, bool $allowNamedPools = false) {
	$path = (string)$path;
	$normalized = preg_replace('#/+#','/', $path);
	if ($normalized === false
		|| $normalized === ''
		|| $normalized[0] !== '/'
		|| str_contains($normalized,"\0")
		|| str_contains($normalized,'/../')
		|| str_ends_with($normalized,'/..')) return false;

	if (!preg_match('#\A(/mnt/([^/]+))(?:/|$)#',$normalized,$matches)) return false;
	$storage = $matches[2];
	$isStandardRoot = preg_match('/\A(?:user|cache|disk[0-9]+)\z/',$storage);
	if (!$isStandardRoot) {
		if (!$allowNamedPools) return false;
		global $docroot;
		static $pools = null;
		$pools ??= pools_filter(@parse_ini_file("$docroot/state/disks.ini",true) ?: []);
		if (!in_array($storage,$pools,true)) return false;
	}
	$root = realpath($matches[1]);
	if ($root === false || (!$isStandardRoot && $root !== $matches[1])) return false;

	// Resolve the existing portion of the path so symlinks cannot escape the allowed root.
	// A missing final path is still valid, but a broken symlink is rejected fail-closed.
	$candidate = $normalized;
	while ($candidate !== '' && $candidate !== '/') {
		$resolved = realpath($candidate);
		if ($resolved !== false) {
			return $resolved === $root || strncmp($resolved,$root.'/',strlen($root)+1) === 0;
		}
		if (is_link($candidate)) return false;
		$parent = dirname($candidate);
		if ($parent === $candidate) break;
		$candidate = $parent;
	}
	return false;
}

function vm_managed_path_allowed($path,$root) {
	if (!is_string($path) || str_contains($path,"\0") || !str_starts_with($path,$root.'/')
		|| str_contains($path,'/../') || str_ends_with($path,'/..')) return false;
	$root = realpath($root);
	if ($root === false) return false;
	$candidate = $path;
	while ($candidate !== '' && $candidate !== '/') {
		$resolved = realpath($candidate);
		if ($resolved !== false) return $resolved === $root || str_starts_with($resolved,$root.'/');
		if (is_link($candidate)) return false;
		$candidate = dirname($candidate);
	}
	return false;
}

function vm_device_path_allowed($path,$type,$root='/dev') {
	$resolved = realpath($path);
	return $resolved !== false && vm_managed_path_allowed($path,$root) && @filetype($resolved) === $type;
}

function vm_domain_xml_allowed($xml) {
	$xml = (string)$xml;
	if ($xml === '' || strlen($xml) > 262144 || preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)) return false;
	$dom = new DOMDocument();
	$dom->resolveExternals = false;
	$dom->substituteEntities = false;
	if (!@$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS)) return false;
	$root = $dom->documentElement;
	if (!$root || $root->localName !== 'domain') return false;
	foreach ($dom->getElementsByTagName('*') as $node) {
		$name = $node->localName;
		$parent = $node->parentNode;
		$parentName = $parent instanceof DOMElement ? $parent->localName : '';
		if (in_array($name,['commandline','arg','env'],true)) return false;
		if ($node->namespaceURI === 'http://libvirt.org/schemas/domain/qemu/1.0') return false;
		if ($name === 'hostdev' && ($parentName !== 'devices' || $node->getAttribute('mode') !== 'subsystem'
			|| !in_array($node->getAttribute('type'),['usb','pci'],true))) return false;
		if ($name === 'filesystem' && ($parentName !== 'devices' || $node->getAttribute('type') !== 'mount')) return false;
		if (in_array($name,['emulator','loader','nvram'],true)) {
			$value = trim($node->textContent);
			if ($name === 'emulator' && $value !== '/usr/local/sbin/qemu'
				&& !preg_match('#\A/usr/bin/qemu-system-[A-Za-z0-9._-]+\z#',$value)) return false;
			if ($name === 'loader') {
				if (!preg_match('#\A(/usr/share/(?:OVMF|edk2|qemu))/[A-Za-z0-9._/-]+\z#',$value,$match)
					|| !vm_managed_path_allowed($value,$match[1])) return false;
			}
			if ($name === 'nvram' && !vm_storage_path_allowed($value,true)
				&& !vm_managed_path_allowed($value,'/etc/libvirt/qemu/nvram')) return false;
		}
		if ($node->hasAttributes()) foreach ($node->attributes as $attribute) {
			$attributeName = $attribute->localName;
			$value = trim($attribute->value);
			// Device names and guest mount tags are not host filesystem paths.
			if ($attributeName === 'dev' && $name !== 'target') {
				if ($name === 'boot' && $parentName === 'os') {
					if (!in_array($value,['hd','fd','cdrom','network'],true)) return false;
				} elseif ($name === 'source' && $parentName === 'disk' && $parent->getAttribute('type') === 'block') {
					if (!vm_device_path_allowed($value,'block')) return false;
				} elseif ($name === 'source' && $parentName === 'input' && $parent->getAttribute('type') === 'evdev') {
					if (!vm_device_path_allowed($value,'char','/dev/input')) return false;
				} elseif ($name === 'source' && $parentName === 'interface' && $parent->getAttribute('type') === 'direct') {
					if (!preg_match('/\A[A-Za-z0-9_.:-]{1,15}\z/D',$value)) return false;
				} else return false;
			}
			if ($attributeName === 'dir') {
				if ($parentName !== 'filesystem' || !in_array($name,['source','target'],true)) return false;
				if ($name === 'source' && !vm_storage_path_allowed($value,true)) return false;
			}
			if ($attributeName === 'path' && !($name === 'binary' && $parentName === 'filesystem'
				&& $value === '/usr/libexec/virtiofsd')) return false;
			if ($attributeName === 'file' && !vm_storage_path_allowed($value,true)) return false;
			if ($name === 'disk' && $attributeName === 'type' && !in_array($value,['file','block'],true)) return false;
		}
	}
	foreach ($dom->getElementsByTagName('disk') as $disk) {
		$source = null;
		foreach ($disk->childNodes as $child) if ($child instanceof DOMElement && $child->localName === 'source') {$source = $child; break;}
		if (!$source) {
			if ($disk->getAttribute('device') !== 'cdrom') return false;
			continue;
		}
		$type = $disk->getAttribute('type');
		if ($type === 'file') {
			if (!$source->hasAttribute('file') || !vm_storage_path_allowed($source->getAttribute('file'),true)) return false;
		} elseif ($type === 'block') {
			if (!$source->hasAttribute('dev') || !vm_device_path_allowed($source->getAttribute('dev'),'block')) return false;
		} else return false;
	}
	return true;
}

function vm_size_arg($value) {
  $value = strtoupper(str_replace(['KB','MB','GB','TB','PB','EB',' ',',','B'],['K','M','G','T','P','E','','',''],trim((string)$value)));
	return preg_match('/\\A(?:0|[1-9][0-9]*)(?:\\.[0-9]+)?[KMGTPE]?\\z/D',$value) ? $value : false;
}

function vm_size_bytes($value) {
	$value = vm_size_arg($value);
	if ($value === false) return false;
	if (preg_match('/\\A([0-9]+(?:\\.[0-9]+)?)([KMGTPE]?)\\z/D',$value,$match)) {
		$units = [''=>0,'K'=>1,'M'=>2,'G'=>3,'T'=>4,'P'=>5,'E'=>6];
		return (float)$match[1] * pow(1024,$units[$match[2]]);
	}
	return false;
}

function vm_template_source_path($name) {
	if (!is_string($name)) return false;
	$base = basename($name);
	if (strlen($base) <= 5 || !str_ends_with(strtolower($base),'.json') || preg_match('/[\x00-\x1f\x7f]/',$base)) return false;
	if (!vm_storage_path_allowed($name,true)) return false;
	$real = realpath($name);
	return $real !== false && is_file($real) && !is_link($name)
		&& vm_storage_path_allowed($real,true) && realpath(dirname($name)) === dirname($real) ? $real : false;
}

$readOnlyActions = ['domain-state','file-info','generate-mac','get-vm-icons','get-usb-devices','snap-list','snap-images','get_storage_fstype','virtio-win-iso-info'];
if ($requestMethod !== 'POST' && !in_array($action,$readOnlyActions,true)) {
	header('Allow: POST');
	http_response_code(405);
	header('Content-Type: application/json');
	die(json_encode(['error' => _('POST required')]));
}

if ($uuid) {
	requireLibvirt();
	$domName = $lv->domain_get_name_by_uuid($uuid);
	if (!$domName) {
		header('Content-Type: application/json');
		die(json_encode(['error' => $lv->get_last_error()]));
	}
}

switch ($action) {
case 'domain-autostart':
	requireLibvirt();
	$arrResponse = $lv->domain_set_autostart($domName, $request['autostart']!='false')
	? ['success' => true, 'autostart' => (bool)$lv->domain_get_autostart($domName)]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-start':
	requireLibvirt();
	$arrResponse = $lv->domain_start($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-start-console':
	requireLibvirt();
	$arrResponse = $lv->domain_start($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	$dom = $lv->get_domain_by_name($domName);
	$vmrcport = $lv->domain_get_vnc_port($dom);
	$wsport = $lv->domain_get_ws_port($dom);
	$protocol = $lv->domain_get_vmrc_protocol($dom);
	if ($vmrcport > 0) {
		$vmrcurl  = autov('/plugins/dynamix.vm.manager/'.$protocol.'.html',true).'&autoconnect=true&host='._var($_SERVER,'HTTP_HOST');
		if ($protocol == "spice") $vmrcurl  .= '&vmname='. urlencode($domName) .'&port=/wsproxy/'.$vmrcport.'/'; else $vmrcurl .= '&port=&path=/wsproxy/'.$wsport.'/';
	}
	if ($protocol == "vnc") $vmrcscale = "&resize=scale"; else $vmrcscale = "";
	$arrResponse['vmrcurl'] = $vmrcurl.$vmrcscale;
	break;

case 'domain-start-consoleRV':
	requireLibvirt();
	$arrResponse = $lv->domain_start($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	$dom = $lv->get_domain_by_name($domName);
	$vmrcport = $lv->domain_get_vnc_port($dom);
	$wsport = $lv->domain_get_ws_port($dom);
	$protocol = $lv->domain_get_vmrc_protocol($dom);
	if ($protocol == "spice") $port= $vmrcport ; else $port=$vmrcport ;
	$vvarray = array() ;
	$vvarray[] = "[virt-viewer]\n";
	$vvarray[] = "type=$protocol\n";
	$vvarrayhost = _var($_SERVER,'HTTP_HOST');
	if (strpos($vvarrayhost,":")) $vvarrayhost = parse_url($vvarrayhost,PHP_URL_HOST);
	$vvarray[] = "host=$vvarrayhost\n" ;
	$vvarray[] = "port=$port\n" ;
	$vvarray[] = "delete-this-file=1\n" ;
	if (!is_dir($domain_system_path."remoteviewer")) mkdir($domain_system_path."remoteviewer") ;
	$vvfile = $domain_system_path."remoteviewer/rv"._var($_SERVER,'HTTP_HOST').".$port.vv" ;
	file_put_contents($vvfile,$vvarray) ;
	$arrResponse['vvfile'] = $vvfile;
	break;

case 'domain-consoleRDP':
	requireLibvirt();
	$dom = $lv->get_domain_by_name($domName);
	$rdpvarray = array() ;
	$myIP = get_vm_ip($dom);
	if ($myIP == NULL) {$arrResponse['error'] = _("No IP, guest agent not installed"); break;}
	$rdparray[] = "full address:s: $myIP\n";
	#$rdparray[] = "administrative session:1\n";
	if (!is_dir($domain_system_path."remoteviewer")) mkdir($domain_system_path."remoteviewer") ;
	$rdpfile = $domain_system_path."remoteviewer/rv"._var($_SERVER,'HTTP_HOST').".$port.rdp" ;
	file_put_contents($rdpfile,$rdparray) ;
	$arrResponse['vvfile'] = $rdpfile;
	break;

case 'domain-consoleRV':
	requireLibvirt();
	$dom = $lv->get_domain_by_name($domName);
	$vmrcport = $lv->domain_get_vnc_port($dom);
	$wsport = $lv->domain_get_ws_port($dom);
	$protocol = $lv->domain_get_vmrc_protocol($dom);
	if ($protocol == "spice") $port= $vmrcport ; else $port=$vmrcport ;
	$vvarray = array() ;
	$vvarray[] = "[virt-viewer]\n";
	$vvarray[] = "type=$protocol\n";
	$vvarrayhost = _var($_SERVER,'HTTP_HOST');
	if (strpos($vvarrayhost,":")) $vvarrayhost = parse_url($vvarrayhost,PHP_URL_HOST);
	$vvarray[] = "host=$vvarrayhost\n" ;
	$vvarray[] = "port=$port\n" ;
	$vvarray[] = "delete-this-file=1\n" ;
	if (!is_dir($domain_system_path."remoteviewer")) mkdir($domain_system_path."remoteviewer") ;
	$vvfile = $domain_system_path."remoteviewer/rv"._var($_SERVER,'HTTP_HOST').".$port.vv" ;
	file_put_contents($vvfile,$vvarray) ;
	$arrResponse['vvfile'] = $vvfile;
	break;

case 'domain-openWebUI':
	requireLibvirt();
	$dom = $lv->get_domain_by_name($domName);
	$WebUI = unscript(_var($request,'vmrcurl'));
	$myIP = get_vm_ip($dom);
	if (strpos($WebUI,"[IP]") && $myIP == NULL)  $arrResponse['error'] = _("No IP, guest agent not installed");
	$WebUI = preg_replace("%\[IP\]%", $myIP, $WebUI);
	$vmnamehypen = str_replace(" ","-",$domName);
	$WebUI = preg_replace("%\[VMNAME\]%", $vmnamehypen, $WebUI);
	if (preg_match("%\[PORT:(\d+)\]%", $WebUI, $matches)) {
		$ConfigPort = $matches[1] ?? '';
		$WebUI = preg_replace("%\[PORT:\d+\]%", $ConfigPort, $WebUI);
	}
	$arrResponse['vmrcurl'] = $WebUI;
	break;


case 'domain-pause':
	requireLibvirt();
	$arrResponse = $lv->domain_suspend($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-resume':
	requireLibvirt();
	$arrResponse = $lv->domain_resume($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-pmsuspend':
	requireLibvirt();
	// No support in libvirt-php to do a dompmsuspend, use virsh tool instead
	exec("virsh dompmsuspend ".escapeshellarg($uuid)." disk 2>&1", $arrOutput, $intReturnCode);
	$arrResponse = $intReturnCode==0
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => str_replace('error: ', '', implode('. ', $arrOutput))];
	break;

case 'domain-pmwakeup':
	requireLibvirt();
	// No support in libvirt-php to do a dompmwakeup, use virsh tool instead
	exec("virsh dompmwakeup ".escapeshellarg($uuid)." 2>&1", $arrOutput, $intReturnCode);
	$arrResponse = $intReturnCode==0
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => str_replace('error: ', '', implode('. ', $arrOutput))];
	break;

case 'domain-restart':
	requireLibvirt();
	$arrResponse = $lv->domain_reboot($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-save':
	requireLibvirt();
	$arrResponse = $lv->domain_save($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-stop':
	requireLibvirt();
	$arrResponse = $lv->domain_shutdown($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	$n = 30; // wait for VM to die
	while ($arrResponse['success'] && $lv->domain_get_state($domName)=='running') {
		sleep(1); if(!--$n) break;
	}
	break;

case 'domain-destroy':
	requireLibvirt();
	$arrResponse = $lv->domain_destroy($domName)
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-delete':
	requireLibvirt();
	$arrResponse = $lv->domain_delete($domName)
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-undefine':
	requireLibvirt();
	$arrResponse = $lv->domain_undefine($domName)
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-define':
	requireLibvirt();
	$xml = $request['xml'] ?? '';
	if (!vm_domain_xml_allowed($xml)) {
		$arrResponse = ['error' => _('VM definition contains an unsupported host resource')];
		break;
	}
	$domName = $lv->domain_define($xml);
	$arrResponse = $domName
	? ['success' => true, 'state' => $lv->domain_get_state($domName)]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-state':
	requireLibvirt();
	$state = $lv->domain_get_state($domName);
	$arrResponse = $state
	? ['success' => true, 'state' => $state]
	: ['error' => $lv->get_last_error()];
	break;

case 'domain-diskdev':
	requireLibvirt();
	$arrResponse = $lv->domain_set_disk_dev($domName, $request['olddev'], $request['diskdev'])
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'cdrom-change':
	requireLibvirt();
	$arrResponse = $lv->domain_change_cdrom($domName, $request['cdrom'], $request['dev'], $request['bus'])
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'change-media':
	requireLibvirt();
	$dev= $request['dev'];
	$file= $request['file'];
	$cmdstr = "virsh change-media ".escapeshellarg($domName)." ".escapeshellarg($dev)." ".escapeshellarg($file); #PHPS -changed
	$rtn=shell_exec($cmdstr)
		? ['success' => true]
		: ['error' => "Change Media Failed"];
	break;

case 'change-media-both':
	requireLibvirt();
	$res = $lv->get_domain_by_name($domName);
	$cdroms = $lv->get_cdrom_stats($res) ;
	$hda = $hdb = false ;
	foreach ($lv->get_cdrom_stats($res) as $cd){
		if ($cd['device'] == 'hda') $hda = true ;
		if ($cd['device'] == 'hdb') $hdb = true ;
	}
	$file= $request['file'];
	if ($file != "" && $hda == false) {
		$cmdstr = "virsh attach-disk ".escapeshellarg($domName)." ".escapeshellarg($file)." hda --type cdrom --targetbus sata --config" ; #PHPS - Changed
	} else {
		if ($file == "") $cmdstr = "virsh change-media ".escapeshellarg($domName)." hda --eject --current"; #PHPS - Changed
		else $cmdstr = "virsh change-media ".escapeshellarg($domName)." hda ".escapeshellarg($file); #PHPS - Changed
	}
	$rtn=shell_exec($cmdstr)
		? ['success' => true]
		: ['error' => "Change Media Failed"];

	if (isset($rtn['error'])) return ;

	$file2 = $request['file2'];
	if ($file2 != "" && $hdb == false) {
		$cmdstr = "virsh attach-disk ".escapeshellarg($domName)." ".escapeshellarg($file2)." hdb --type cdrom --targetbus sata --config" ; #PHPS - Changed
	} else  {
		if ($file2 == "") $cmdstr = "virsh change-media ".escapeshellarg($domName)." hdb --eject --current";#PHPS - Changed
		else $cmdstr = "virsh change-media ".escapeshellarg($domName)." hdb ".escapeshellarg($file2); #PHPS - Changed
	}
	$rtn=shell_exec($cmdstr)
		? ['success' => true]
		: ['error' => "Change Media Failed"];
	break;

case 'memory-change':
	requireLibvirt();
	$arrResponse = $lv->domain_set_memory($domName, $request['memory']*1024)
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'vcpu-change':
	requireLibvirt();
	$arrResponse = $lv->domain_set_vcpu($domName, $request['vcpu'])
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'bootdev-change':
	requireLibvirt();
	$arrResponse = $lv->domain_set_boot_device($domName, $request['bootdev'])
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'disk-remove':
	requireLibvirt();
	// libvirt-php has an issue with detaching a disk, use virsh tool instead
	exec("virsh detach-disk ".escapeshellarg($uuid)." ".escapeshellarg($request['dev'])." 2>&1", $arrOutput, $intReturnCode);
	$arrResponse = $intReturnCode==0
	? ['success' => true]
	: ['error' => str_replace('error: ', '', implode('. ', $arrOutput))];
	break;

case 'snap-create':
	requireLibvirt();
	$arrResponse = $lv->domain_snapshot_create($domName)
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'snap-create-external':
	requireLibvirt();
	$arrResponse = vm_snapshot($domName,$request['snapshotname'],$request['desc'],$request['free'],$request['fstype'],$request['memorydump']) ;
	break;

case 'snap-images':
	requireLibvirt();
	$html = vm_snapimages($domName,$request['snapshotname'],$request['only']) ;
	$arrResponse = ['html' => $html , 'success' => true] ;
	break;

case 'snap-list':
	requireLibvirt();
	$arrResponse = ($data = getvmsnapshots($domName))
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	$datartn = "";
	foreach($data as $snap=>$snapdetail) {
		$snapshotdatetime = date("Y-m-d H:i:s",$snapdetail["creationtime"]) ;
		$datartn  .= "<option value='$snap'>$snap  $snapshotdatetime</option>" ;
	}
	$arrResponse['html'] = $datartn ;
	break;

case 'snap-revert-external':
	requireLibvirt();
	$arrResponse = vm_revert($domName,$request['snapshotname'],$request['remove'], $request['removemeta']) ;
	break;

case 'snap-remove-external':
	requireLibvirt();
	$arrResponse = vm_snapremove($domName,$request['snapshotname']) ;
	break;

case 'snap-delete':
	requireLibvirt();
	$arrResponse = $lv->domain_snapshot_delete($domName, $request['snap'])
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'snap-revert':
	requireLibvirt();
	$arrResponse = $lv->domain_snapshot_revert($domName, $request['snap'])
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'snap-desc':
	requireLibvirt();
	$arrResponse = $lv->snapshot_set_metadata($domName, $request['snap'], $request['snapdesc'])
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	break;

case 'get_storage_fstype':
	$fstype = get_storage_fstype(unscript(_var($request,'storage')));
	$arrResponse = $fstype === false
	? ['error' => 'Invalid storage']
	: ['fstype' => $fstype , 'success' => true];
	break;

case 'vm-removal':
	requireLibvirt();
	$arrResponse = ($data = getvmsnapshots($domName))
	? ['success' => true]
	: ['error' => $lv->get_last_error()];
	$datartn = $disksrtn = "";
	foreach($data as $snap=>$snapdetail) {
		$snapshotdatetime = date("Y-m-d H:i:s",$snapdetail["creationtime"]) ;
		$datartn  .= "$snap  $snapshotdatetime\n" ;
	}
	$disks = $lv->get_disk_stats($domName);

	foreach($disks as $diskid=>$diskdetail) {
	if ($diskid == 0) $pathinfo = pathinfo($diskdetail['file']);
	}

	$list = glob($pathinfo['dirname']."/*");
	$uuid = $lv->domain_get_uuid($domName);

	$list2 = glob("/etc/libvirt/qemu/nvram/*$uuid*");
	$listnew = array();
	$list=array_merge($list,$list2);
	foreach($list as $key => $listent)
	{
		$pathinfo = pathinfo($listent);
		$listnew[] = "{$pathinfo['basename']} ({$pathinfo['dirname']})";
	}
	sort($listnew,SORT_NATURAL);
	$listcount = count($listnew);
	$snapcount = count($data);
	$disksrtn=implode("\n",$listnew);



	if (strpos($dirname,'/mnt/user/')===0) {
		$realdisk = trim(shell_exec("getfattr --absolute-names --only-values -n system.LOCATION ".escapeshellarg($dirname)." 2>/dev/null") ?? '');
		if (!empty($realdisk)) {
			$dirname = str_replace('/mnt/user/', "/mnt/$realdisk/", $dirname);
		}
	}
	$fstype = trim(shell_exec(" stat -f -c '%T' ".escapeshellarg($dirname))); #PHPS - Changed
	$html = '<table class="snapshot">
	<tr><td>'._('VM Being removed').':</td><td><span id="VMBeingRemoved">'.$domName.'</span></td></tr>
	<tr><td>'._('Remove all files').':</td><td><input type="checkbox" id="All" checked value="" ></td></tr>
	<tr><td>'._('Files being removed').':</td><td><textarea id="textfiles" class="xml" rows="'.$listcount.'" style="white-space: pre; overflow: auto; width:600px" disabled>'.$disksrtn.'</textarea></td></tr>
	<tr><td>'._('Snapshots being removed').':</td><td><textarea id="textsnaps" rows="'.$snapsount.'" cols="80" disabled>'.$datartn.'</textarea></td></tr>
	</table>';
	$arrResponse = ['html' => $html , 'success' => true] ;
	break;

case 'disk-create':
	$disk = $request['disk'];
	$driver = $request['driver'];
	$size = str_replace(["KB","MB","GB","TB","PB", " ", ","], ["K","M","G","T","P", "", ""], strtoupper($request['size']));
	$dir = dirname($disk);
	#if (!is_dir($dir)) mkdir($dir);
	if (!is_dir($dir)) my_mkdir($dir);
	// determine the actual disk if user share is being used
	$dir = transpose_user_path($dir);
	$strLastLine = exec("qemu-img create -q -f ".escapeshellarg($driver)." ".escapeshellarg($disk)." ".escapeshellarg($size)." 2>&1", $out, $status);
	$arrResponse = empty($status)
	? ['success' => true]
	: ['error' => $strLastLine];
	break;

case 'disk-resize':
	$dev = unscript(_var($request,'dev'));
	$disk = false;
	$old_capacity = false;
	if (preg_match('/\\A[A-Za-z0-9._-]+\\z/D',$dev)) foreach ($lv->get_disk_stats($domName) as $diskInfo) {
		if (($diskInfo['device'] ?? '') !== $dev) continue;
		$disk = $diskInfo['file'] ?? false;
		$old_capacity = (float)($diskInfo['capacity'] ?? 0);
		break;
	}
	$capacity = vm_size_arg($request['cap'] ?? '');
	$diskReal = $disk ? realpath($disk) : false;
	$mntReal = realpath('/mnt');
	if (!$diskReal || !$mntReal || strncmp($diskReal,$mntReal.'/',strlen($mntReal)+1)!==0) {
		$arrResponse = ['error' => _('Invalid disk device')];
		break;
	}
	if ($capacity === false || vm_size_bytes($capacity) <= $old_capacity) {
		$arrResponse = ['error' => _('Disk capacity must be greater than the current capacity')];
		break;
	}
	if ($disk && $capacity !== false){
		$strLastLine = exec("qemu-img resize -q ".escapeshellarg($diskReal)." ".escapeshellarg($capacity)." 2>&1", $out, $status);
		$arrResponse = empty($status)
		? ['success' => true]
		: ['error' => $strLastLine];
	}
	break;

case 'file-info':
	$file = $request['file'];
	$arrResponse = [
		'isfile' => (!empty($file) ? is_file($file) : false),
		'isdir' => (!empty($file) ? is_dir($file) : false),
		'isblock' => (!empty($file) ? is_block($file) : false),
		'resizable' => false
	];
	// if file, get size and format info
	if (is_file($file)) {
		$json_info = getDiskImageInfo($file);
		if (!empty($json_info)) {
			$intDisplaySize = (int)$json_info['virtual-size'];
			$intShifts = 0;
			while (!empty($intDisplaySize) && (floor($intDisplaySize) == $intDisplaySize) && isset($arrSizePrefix[$intShifts])) {
				$arrResponse['display-size'] = $intDisplaySize.$arrSizePrefix[$intShifts];
				$intDisplaySize /= 1024;
				$intShifts++;
			}
			$arrResponse['virtual-size'] = $json_info['virtual-size'];
			$arrResponse['actual-size'] = $json_info['actual-size'];
			$arrResponse['format'] = $json_info['format'];
			$arrResponse['dirty-flag'] = $json_info['dirty-flag'];
			$arrResponse['resizable'] = true;
		}
	} elseif (is_block($file)) {
		$strDevSize = trim(shell_exec("blockdev --getsize64 ".escapeshellarg($file)));
		if (!empty($strDevSize) && is_numeric($strDevSize)) {
			$arrResponse['actual-size'] = (int)$strDevSize;
			$arrResponse['format'] = 'raw';
			$intDisplaySize = (int)$strDevSize;
			$intShifts = 0;
			while (!empty($intDisplaySize) && ($intDisplaySize >= 2) && isset($arrSizePrefix[$intShifts])) {
				$arrResponse['display-size'] = round($intDisplaySize, 0).$arrSizePrefix[$intShifts];
				$intDisplaySize /= 1000; // 1000 looks better than 1024 for block devs
				$intShifts++;
			}
		}
	}
	break;

case 'generate-mac':
	requireLibvirt();
	$arrResponse = ['mac' => $lv->generate_random_mac_addr()];
	break;

case 'get-vm-icons':
	$arrImages = [];
	foreach (glob("$docroot/plugins/dynamix.vm.manager/templates/images/*.png") as $png_file) {
		$arrImages[] = [
			'custom' => false,
			'basename' => basename($png_file),
			'url' => '/plugins/dynamix.vm.manager/templates/images/'.basename($png_file)
		];
	}
	$arrResponse = $arrImages;
	break;

case 'get-usb-devices':
	$arrValidUSBDevices = getValidUSBDevices();
	$arrResponse = $arrValidUSBDevices;
	break;

case 'hot-attach-usb':
	//TODO - If usb is a block device, then attach as a <disk type="usb"> otherwise <hostdev type="usb">
	/*
		<hostdev mode='subsystem' type='usb'>
			<source startupPolicy='optional'>
				<vendor id='0x1234'/>
				<product id='0xbeef'/>
			</source>
		</hostdev>
	<disk type='block' device='disk'>
			<driver name='qemu' type='raw'/>
			<source dev='/dev/sda'/>
			<target dev='hdX' bus='virtio'/>
		</disk>
	*/
	break;

case 'hot-detach-usb':
	//TODO
	break;

case 'cmdlineoverride':
	if (is_file('/boot/syslinux/syslinux.cfg')) {
		$cfg = '/boot/syslinux/syslinux.cfg';
		$env = 'syslinux';
		$bootcfg = file($cfg, FILE_IGNORE_NEW_LINES+FILE_SKIP_EMPTY_LINES);
	} elseif (is_file('/boot/grub/grub.cfg')) {
		$cfg = '/boot/grub/grub.cfg';
		$env = 'grub';
		$bootcfg = file($cfg, FILE_IGNORE_NEW_LINES);
	}
	$m1 = embed($bootcfg, $env, 'pcie_acs_override', $request['pcie']);
	$m2 = embed($bootcfg, $env, 'vfio_iommu_type1.allow_unsafe_interrupts', $request['vfio']);
	if ($m1||$m2) file_put_contents($cfg, implode("\n",$bootcfg)."\n");
	$arrResponse = ['success' => true, 'modified' => $m1|$m2];
	break;

case 'reboot':
	if (is_file('/boot/syslinux/syslinux.cfg')) {
		$cfg = '/boot/syslinux/syslinux.cfg';
		$env = 'syslinux';
	} elseif (is_file('/boot/grub/grub.cfg')) {
		$cfg = '/boot/grub/grub.cfg';
		$env = 'grub';
	}
	$bootcfg = file($cfg, FILE_IGNORE_NEW_LINES+FILE_SKIP_EMPTY_LINES);
	$cmdline = explode(' ',file_get_contents('/proc/cmdline'));
	$pcie = $vfio = '';
	foreach ($cmdline as $cmd) {
		if (scan($cmd,'pcie_acs_override')) $pcie = explode('=',$cmd)[1];
		if (scan($cmd,'allow_unsafe_interrupts')) $vfio = explode('=',$cmd)[1];
	}
	$m1 = embed($bootcfg, $env, 'pcie_acs_override', $pcie);
	$m2 = embed($bootcfg, $env, 'vfio_iommu_type1.allow_unsafe_interrupts', $vfio);
	$arrResponse = ['success' => true, 'modified' => $m1|$m2];
	break;

case 'virtio-win-iso-info':
	$path = $request['path'];
	$file = $request['file'];
	$pid = pgrep('-f "VirtIOWin_'.basename($file, '.iso').'_install.sh"', false);
	if (empty($file)) {
		$arrResponse = ['exists' => false, 'pid' => $pid];
		break;
	}
	if (is_file($file)) {
		$arrResponse = ['exists' => true, 'pid' => $pid, 'path' => $file];
		break;
	}
	if (empty($path) || !is_dir($path)) {
		$path = '/mnt/user/isos/';
	} else {
		$path = str_replace('//', '/', $path.'/');
	}
	$file = $path.$file;
	$arrResponse = is_file($file)
	? ['exists' => true, 'pid' => $pid, 'path' => $file]
	: ['exists' => false, 'pid' => $pid];
	break;

case 'virtio-win-iso-download':
	$arrDownloadVirtIO = [];
	$strKeyName = basename($request['download_version'], '.iso');
	if (array_key_exists($strKeyName, $virtio_isos)) {
		$arrDownloadVirtIO = $virtio_isos[$strKeyName];
	}
	if (empty($arrDownloadVirtIO)) {
		$arrResponse = ['error' => _('Unknown version').': '.$request['download_version']];
	} elseif (empty($request['download_path'])) {
		$arrResponse = ['error' => _('Specify a ISO storage path first')];
	} elseif (!is_dir($request['download_path'])) {
		$arrResponse = ['error' => _("ISO storage path doesn't exist, please create the user share (or empty folder) first")];
	} elseif (substr(realpath($request['download_path'])?:'',0,5) != '/mnt/') {
		$arrResponse = ['error' => _('Invalid storage path')];
	} else {
		@mkdir($request['download_path'], 0777, true);
		$request['download_path'] = realpath($request['download_path']).'/';
		// Check free space
		if (disk_free_space($request['download_path']) < $arrDownloadVirtIO['size']+10000) {
			$arrResponse['error'] = sprintf(_('Not enough free space, need at least %s MB'), ceil($arrDownloadVirtIO['size']/1000000));
			break;
		}
		$boolCheckOnly = !empty($request['checkonly']);
		$strInstallScript = '/tmp/VirtIOWin_'.$strKeyName.'_install.sh';
		$strInstallScriptPgrep = '-f "VirtIOWin_'.$strKeyName.'_install.sh"';
		$strTargetFile = $request['download_path'].$arrDownloadVirtIO['name'];
		$strLogFile = $strTargetFile.'.log';
		$strMD5File = $strTargetFile.'.md5';
		$strMD5StatusFile = $strTargetFile.'.md5status';
		// Save to /boot/config/domain.conf
		$domain_cfg['MEDIADIR'] = $request['download_path'];
		$domain_cfg['VIRTIOISO'] = $strTargetFile;
		$tmp = ''; $monitor = '/tmp/wget.monitor'; $dots = '... ';
		foreach ($domain_cfg as $key => $value) $tmp .= "$key=\"$value\"\n";
		file_put_contents($domain_cfgfile, $tmp);
		$strDownloadCmd = 'wget -cO '.escapeshellarg($strTargetFile).' '.escapeshellarg($arrDownloadVirtIO['url']);
		$strDownloadPgrep = '-f "wget.*'.$strTargetFile.'.*'.$arrDownloadVirtIO['url'].'"';
		$strVerifyCmd = $arrDownloadVirtIO['md5'] ? 'md5sum -c '.escapeshellarg($strMD5File) : 'md5sum '.escapeshellarg($strTargetFile);
		$strVerifyPgrep = '-f "md5sum.*'.($arrDownloadVirtIO['md5'] ? $strMD5File : $strTargetFile).'"';
		$strCleanCmd = '(chmod 777 '.escapeshellarg($request['download_path']).' '.escapeshellarg($strTargetFile).'; chown nobody:users '.escapeshellarg($request['download_path']).' '.escapeshellarg($strTargetFile).'; rm -f '.escapeshellarg($strMD5File).' '.escapeshellarg($strMD5StatusFile).')';
		//$strCleanPgrep = '-f "chmod.*chown.*rm.*'.$strMD5StatusFile.'"';
		$strAllCmd = "#!/bin/bash\n\n";
		$strAllCmd .= $strDownloadCmd.' >>'.escapeshellarg($strLogFile)." 2>".escapeshellarg($monitor)." && sleep 1 && "; #PHPS - Changed
		$strAllCmd .= 'echo "'.$arrDownloadVirtIO['md5'].'  '.$strTargetFile.'" >'.escapeshellarg($strMD5File).' && sleep 3 && ';
		$strAllCmd .= $strVerifyCmd.' >'.escapeshellarg($strMD5StatusFile).' 2>/dev/null && sleep 3 && ';
		$strAllCmd .= $strCleanCmd.' >>'.escapeshellarg($strLogFile).' 2>&1 && ';
		$strAllCmd .= 'rm -f '.escapeshellarg($strLogFile).' '.escapeshellarg($strInstallScript).' '.escapeshellarg($monitor); #PHPS - Changed
		$arrResponse = [];
		if (file_exists($strTargetFile)) {
			if (!file_exists($strLogFile)) {
				if (!pgrep($strDownloadPgrep, false)) {
					// Status = done
					$arrResponse['status'] = _('Done');
					$arrResponse['localpath'] = $strTargetFile;
					$arrResponse['localfolder'] = dirname($strTargetFile);
				} else {
					// Status = cleanup
					$arrResponse['status'] = _('Cleanup').$dots;
				}
			} else {
				if (pgrep($strDownloadPgrep, false)) {
					// Get Download progress and eta
					[$done,$eta] = my_explode(' ',exec("tail -2 ".escapeshellarg($monitor)." |awk 'NF==9 {print \$7,\$9;exit}'")); #PHPS - Changed
					$arrResponse['status'] = _('Downloading').$dots.$done.',&nbsp;&nbsp;'._('ETA').': '.$eta;
				} elseif (pgrep($strVerifyPgrep, false)) {
					// Status = running md5 check
					$arrResponse['status'] = _('Verifying').$dots;
				} elseif (file_exists($strMD5StatusFile)) {
					// Status = running extract
					$arrResponse['status'] = _('Cleanup').$dots;
					// Examine md5 status
					$strMD5StatusContents = file_get_contents($strMD5StatusFile);
					if (strpos($strMD5StatusContents, ': FAILED')!==false) {
						// ERROR: MD5 check failed
						unset($arrResponse['status']);
						$arrResponse['error'] = _('MD5 verification failed, your download is incomplete or corrupted');
					} elseif (!$arrDownloadVirtIO['md5']) {
						// MD5 checksum & size missing: add these
						$fedora = '/var/tmp/fedora-virtio-isos';
						if (file_exists($fedora)) {
							$virtio_isos = unserialize(file_get_contents($fedora));
							$iso = basename($arrDownloadVirtIO['name'], '.iso');
							$virtio_isos[$iso]['size'] = filesize($strTargetFile);
							$virtio_isos[$iso]['md5'] = explode(' ',$strMD5StatusContents)[0];
							file_put_contents($fedora,serialize($virtio_isos));
						}
					}
				} elseif (!file_exists($strMD5File)) {
					@unlink($monitor);
					// Status = running md5 check
					$arrResponse['status'] = _('Downloading').$dots.'100%';
					if (!pgrep($strInstallScriptPgrep, false) && !$boolCheckOnly) {
						// Run all commands
						file_put_contents($strInstallScript, $strAllCmd);
						chmod($strInstallScript, 0777);
						exec($strInstallScript.' >/dev/null 2>&1 &'); 
					}
				}
			}
		} elseif (!$boolCheckOnly) {
			@unlink($monitor);
			if (!pgrep($strInstallScriptPgrep, false)) {
				// Run all commands
				file_put_contents($strInstallScript, $strAllCmd);
				chmod($strInstallScript, 0777);
				exec($strInstallScript.' >/dev/null 2>&1 &');
			}
			$arrResponse['status'] = _('Downloading').$dots.'0%';
		}
		$arrResponse['pid'] = pgrep($strInstallScriptPgrep, false);
	}
	break;

case 'virtio-win-iso-cancel':
	$arrDownloadVirtIO = [];
	$strKeyName = basename($request['download_version'], '.iso');
	if (array_key_exists($strKeyName, $virtio_isos)) {
		$arrDownloadVirtIO = $virtio_isos[$strKeyName];
	}
	if (empty($arrDownloadVirtIO)) {
		$arrResponse = ['error' => _('Unknown version').': '.$request['download_version']];
	} elseif (empty($request['download_path'])) {
		$arrResponse = ['error' => _('ISO storage path was empty')];
	} elseif (!is_dir($request['download_path'])) {
		$arrResponse = ['error' => _("ISO storage path doesn't exist")];
	} else {
		$strInstallScriptPgrep = '-f "VirtIOWin_'.$strKeyName.'_install.sh"';
		$pid = pgrep($strInstallScriptPgrep, false);
		if (!$pid) {
			$arrResponse = ['error' => _('Not running')];
		} else {
			if (!posix_kill($pid, SIGTERM)) {
				$arrResponse = ['error' => _("Wasn't able to stop the process")];
			} else {
				$strTargetFile = $request['download_path'].$arrDownloadVirtIO['name'];
				$strLogFile = $strTargetFile.'.log';
				$strMD5File = $strTargetFile.'.md5';
				$strMD5StatusFile = $strTargetFile.'.md5status';
				@unlink($strTargetFile);
				@unlink($strMD5File);
				@unlink($strMD5StatusFile);
				@unlink($strLogFile);
				$arrResponse['status'] = _('Done');
			}
		}
	}
	break;

case 'virtio-win-iso-remove':
	$path = $request['path'];
	$file = $request['file'];
	$pid = pgrep('-f "VirtIOWin_'.basename($file, '.iso').'_install.sh"', false);
	if (empty($file) || substr($file, -4) !== '.iso') {
		$arrResponse = ['success' => false];
		break;
	}
	if ($pid !== false) {
		$arrResponse = ['success' => false];
		break;
	}
	if (is_file($file)) {
		foreach (glob($file.'*') as $name) unlink($name);
		$arrResponse = ['success' => true];
		break;
	}
	if (empty($path) || !is_dir($path)) {
		$path = '/mnt/user/isos/';
	} else {
		$path = str_replace('//', '/', $path.'/');
	}
	if (is_file($path.$file)) {
		foreach (glob($path.$file.'*') as $name) unlink($name);
		$arrResponse = ['success' => true];
	}
	break;

case 'vm-template-remove':
	$template = $request['template'];
	$templateslocation = "/boot/config/plugins/dynamix.vm.manager/savedtemplates.json";
	if (is_file($templateslocation)){
		$ut = json_decode(file_get_contents($templateslocation),true) ;
		unset($ut[$template]);
		file_put_contents($templateslocation,json_encode($ut,JSON_PRETTY_PRINT));
	}
	$arrResponse = ['success' => true];
	break;

case 'vm-template-import':
	$template = $request['template'];
	$name = $request['name'];
	$replace = $request['replace'];
	$templateslocation = "/boot/config/plugins/dynamix.vm.manager/savedtemplates.json";

	if ($template==="*file") {
		$source = vm_template_source_path($name);
		if (!$source) {
			$arrResponse = ['success' => false, 'error' => _('Invalid template file')];
			break;
		}
		$template=json_decode(file_get_contents($source));
		if ($template === null && json_last_error() !== JSON_ERROR_NONE) {
			$arrResponse = ['success' => false, 'error' => _('Invalid template JSON')];
			break;
		}
		$name = $source;
	}

	$namepathinfo = pathinfo($name);
	$template_name = $namepathinfo['filename'];

	if (is_file($templateslocation)){
		$ut = json_decode(file_get_contents($templateslocation),true) ;
		if (isset($ut[$template_name]) && $replace == "no"){
			$arrResponse = ['success' => false, 'error' => _("Template exists")];
		} else {
			$ut[$template_name] = $template;
			$error = file_put_contents($templateslocation,json_encode($ut,JSON_PRETTY_PRINT));;
			if ($error !== false)  $arrResponse = ['success' => true];
			else {
				$arrResponse = ['success' => false, 'error' => _("Template file write failed")];
			}
		}
	}
	break;

default:
	$arrResponse = ['error' => _('Unknown action')." '$action'"];
	break;
}

header('Content-Type: application/json');
die(json_encode($arrResponse));
