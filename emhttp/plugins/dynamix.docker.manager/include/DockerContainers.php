<?PHP
/* Copyright 2005-2025, Lime Technology
 * Copyright 2012-2025, Bergware International.
 * Copyright 2014-2021, Guilherme Jardim, Eric Schultz, Jon Panozzo.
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
require_once "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php";

// add translations
$_SERVER['REQUEST_URI'] = 'docker';
require_once "$docroot/webGui/include/Translations.php";

$DockerClient    = new DockerClient();
$DockerTemplates = new DockerTemplates();
$containers      = $DockerClient->getDockerContainers();
$images          = $DockerClient->getDockerImages();
$user_prefs      = $dockerManPaths['user-prefs'];
$autostart_file  = $dockerManPaths['autostart-file'];

if (!$containers && !$images) {
  echo "<tr><td colspan='10' style='text-align:center;padding-top:12px'>"._('No Docker containers installed')."</td></tr>";
  return;
}

if (file_exists($user_prefs)) {
  $prefs = (array)@parse_ini_file($user_prefs);
  $sort = [];
  foreach ($containers as $ct) $sort[] = array_search($ct['Name'],$prefs);
  array_multisort($sort,SORT_NUMERIC,$containers);
  unset($sort);
}

// get host interface IP address
$host = DockerUtil::host();

// Read container info
$allInfo = $DockerTemplates->getAllInfo();
$docker = [];
$null = '0.0.0.0';

$autostart = (array)@file($autostart_file,FILE_IGNORE_NEW_LINES);
$names = array_map('var_split',$autostart);

function tailscale_stats($name) {
  return DockerUtil::tailscaleStatus($name) ?: '';
}
$TS_derp_list      = DockerUtil::tailscaleDerpMap() ?: '';
$TS_latest_version = DockerUtil::tailscaleLatestVersion() ?: '';

function my_lang_time($text) {
  [$number, $text] = my_explode(' ',$text,2);
  return sprintf(_("%s $text"),$number);
}
function my_lang_log($text) {
  global $language;
  if (isset($language['healthy'])) $text = str_replace('healthy',$language['healthy'],$text);
  if (isset($language['Exited'])) $text = str_replace('Exited',$language['Exited'],$text);
  if (strpos($text,'ago')!==false) {
    [$t1,$t2] = my_explode(') ',$text);
    return $t1.'): '.my_lang_time($t2);
  }
  return _(_($text),2);
}
// Why a container has no network, and what to do about it. The names are the containers it depends on.
function network_lost($ct) {
  $lost = $ct['NetworkLost'];
  $name = $ct['Name'];
  $paused = $lost['Paused'] ?: ($ct['Paused'] ? $name : '');
  if (count($lost['Start']) > 1) {
    $text = sprintf(_('%s, which provides it, is not running. Start in this order: %s.'),$lost['Name'],implode(', ',$lost['Start']));
  } elseif (!$lost['Up'] && $paused) {
    $text = sprintf(_('%s, which provides it, is not running. Start %s, then resume and restart %s.'),$lost['Name'],$lost['Name'],$paused);
  } elseif (!$lost['Up']) {
    $text = sprintf(_('%s, which provides it, is not running. Start %s to reconnect %s.'),$lost['Name'],$lost['Name'],$name);
  } elseif ($paused && $paused === $lost['First']) {
    $text = sprintf(_('%s, which provides it, was restarted. Resume %s, then restart it.'),$lost['Name'],$paused);
  } elseif ($paused) {
    $text = sprintf(_('%s, which provides it, was restarted. Restart %s, then resume and restart %s.'),$lost['Name'],$lost['First'],$paused);
  } elseif ($lost['First'] !== $name) {
    $text = sprintf(_('%s, which provides it, was restarted. Restart %s to reconnect both.'),$lost['Name'],$lost['First']);
  } else {
    $text = sprintf(_('%s, which provides it, was restarted. Restart %s to reconnect it.'),$lost['Name'],$name);
  }
  return "<div class='network-lost'><span class='orange-text'><i class='fa fa-chain-broken fa-fw'></i> "._('No network')."</span><br>".htmlspecialchars($text)."</div>";
}
foreach ($containers as $ct) {
  $name = $ct['Name'];
  $id = $ct['Id'];
  $info = &$allInfo[$name];
  $running = $info['running'] ? 1 : 0;
  $paused = $info['paused'] ? 1 : 0;
  $is_autostart = $info['autostart'] ? 'true':'false';
  $composestack = isset($ct['ComposeProject']) ? $ct['ComposeProject'] : '';
  $updateStatus = substr($ct['NetworkMode'], -4) == ':???' ? 2 : ($info['updated'] == 'true' ? 0 : ($info['updated'] == 'false' ? 1 : 3));
  $template = $info['template']??'';
  $shell = $info['shell']??'';
  $webGui = $info['url']??'';
  $TShostname = isset($ct['TSHostname']) ? $ct['TSHostname'] : '';
  $TSwebGui = $info['TSurl']??'';
  $support = html_entity_decode($info['Support']??'');
  $project = html_entity_decode($info['Project']??'');
  $registry = html_entity_decode($info['registry']??'');
  $donateLink = html_entity_decode($info['DonateLink']??'');
  $readme = html_entity_decode($info['ReadMe']??'');
  $menu = sprintf("onclick=\"addDockerContainerContext('%s','%s','%s',%s,%s,%s,%s,%s,%s,'%s','%s','%s','%s','%s', '%s','%s')\"", addslashes($name), addslashes($ct['ImageId']), addslashes($template), $running, $paused, $updateStatus, $is_autostart, htmlspecialchars(json_encode((string)$webGui, JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8'), htmlspecialchars(json_encode((string)$TSwebGui, JSON_INVALID_UTF8_SUBSTITUTE), ENT_QUOTES, 'UTF-8'), $shell, $id, addslashes($support), addslashes($project),addslashes($registry),addslashes($donateLink),addslashes($readme));
  $docker[] = "docker.push({name:'$name',id:'$id',state:$running,pause:$paused,update:$updateStatus});";
  $shape = $running ? ($paused ? 'pause' : 'play') : 'square';
  $status = $running ? ($paused ? 'paused' : 'started') : 'stopped';
  $color = $status=='started' ? 'green-text' : ($status=='paused' ? 'orange-text' : 'red-text');
  $update = $updateStatus==1 && !empty($compose) ? 'blue-text' : '';
  $icon = $info['icon'] ?: '/plugins/dynamix.docker.manager/images/question.png';
  $image = substr($icon,-4)=='.png' ? "<img src='$icon?".filemtime("$docroot{$info['icon']}")."' class='img' onerror=\"this.onerror=null;this.src='/plugins/dynamix.docker.manager/images/question.png';\">" : (substr($icon,0,5)=='icon-' ? "<i class='$icon img'></i>" : "<i class='fa fa-$icon img'></i>");
  $wait = var_split($autostart[array_search($name,$names)]??'',1);
  $networks = [];
  $network_ips = [];
  $ports_internal = [];
  $ports_external = [];
  if (isset($ct['Ports']['vlan'])) {
    foreach ($ct['Ports']['vlan'] as $i) {
      $ports_external[] = sprintf('%s', $i);
    }
    $ports_internal[0] = sprintf('%s', 'all');
  }
  foreach($ct['Networks'] as $netName => $netVals) {
    $networks[] = $netName;
    $network_ip = $running ? htmlspecialchars((string)$netVals['IPAddress']) : '';
    $network_mac = $running ? htmlspecialchars((string)($netVals['MacAddress'] ?? '')) : '';
    $network_ips[] = $network_mac ? "$network_ip<span class='advanced'><br>$network_mac</span>" : $network_ip;
    if (isset($ct['Networks']['host'])) {
      $ports_external[] = sprintf('%s', $netVals['IPAddress']);
      $ports_internal[0] = sprintf('%s', 'all');
    } elseif (!isset($ct['Ports']['vlan']) || strpos($ct['NetworkMode'],'container:')!==false) {
      foreach ($ct['Ports'] as $port) {
        if (_var($port,'PublicPort') && _var($port,'Driver') == 'bridge') {
          if (_var($port, "HostIp") != "") $hostip = _var($port, "HostIp"); else $hostip = $host;
          $ports_external[] = sprintf('%s:%s', $hostip, strtoupper(_var($port,'PublicPort')));
        }
        if ((!isset($ct['Networks']['host'])) || (!isset($ct['Networks']['vlan']))) {
          $ports_internal[] = sprintf('%s:%s', _var($port,'PrivatePort'), strtoupper(_var($port,'Type')));
        }
      }
    }
  }
  $paths = [];
  $ct['Volumes'] = is_array($ct['Volumes']) ? $ct['Volumes'] : [];
  foreach ($ct['Volumes'] as $mount) {
    [$host_path,$container_path,$access_mode] = my_explode(':',$mount,3);
    $paths[] = sprintf('%s<i class="fa fa-%s" style="margin:0 6px"></i>%s', htmlspecialchars($container_path), $access_mode=='ro'?'long-arrow-left':'arrows-h', htmlspecialchars($host_path));
  }
  echo "<tr class='sortable'><td class='ct-name' style='width:220px;padding:8px'><i class='fa fa-arrows-v mover orange-text'></i>";
  if ($template && empty($composestack)) {
    $appname = "<a class='exec' onclick=\"editContainer('".addslashes(htmlspecialchars($name))."','".addslashes(htmlspecialchars($template))."')\">".htmlspecialchars($name)."</a>";
  } else {
    $appname = htmlspecialchars($name);
  }
  echo "<span class='outer'><span id='$id' $menu class='hand'>$image</span><span class='inner'><span class='appname $update'>$appname</span><br><i id='load-$id' class='fa fa-$shape $status $color'></i><span class='state'>"._($status).(!empty($composestack) ? '<br/>Compose Stack: '.$composestack : '')."</span></span></span>";
  echo "<div class='advanced' style='margin-top:8px'>"._('Container ID').": $id<br>";
  if ($ct['BaseImage']) echo "<i class='fa fa-cubes' style='margin-right:5px'></i>".htmlspecialchars($ct['BaseImage'])."<br>";
  echo _('By').": ";
  $registry = $info['registry'];
  ['strRepo' => $author, 'strTag' => $version] = DockerUtil::parseImageTag($ct['Image']);
  if ($registry) {
    echo "<a href='".htmlspecialchars($registry)."' target='_blank'>".htmlspecialchars(compress($author,24))."</a>";
  } else {
    echo htmlspecialchars(compress($author,24));
  }
  echo "</div></td><td class='updatecolumn'>";
  switch ($updateStatus) {
    case 0:
      if ($ct['Manager'] == "dockerman") {
        echo "<span class='green-text' style='white-space:nowrap;'><i class='fa fa-check fa-fw'></i> "._('up-to-date')."</span>";
        echo "<div class='advanced'><a class='exec' onclick=\"updateContainer('".addslashes(htmlspecialchars($name))."');\"><span style='white-space:nowrap;'><i class='fa fa-cloud-download fa-fw'></i> "._('force update')."</span></a></div>";
      } elseif (!empty($composestack)) {
        echo "<div><span><i class='fa fa-docker fa-fw'/></i> "._("Compose")."</span></div>";
      } else {
        echo "<div><span><i class='fa fa-docker fa-fw'/></i> "._("3rd Party")."</span></div>";
      }
      break;
    case 1:
      echo "<div class='advanced'><span class='orange-text' style='white-space:nowrap;'><i class='fa fa-flash fa-fw'></i> "._('update ready')."</span></div>";
      if ($ct['Manager'] == "dockerman") {
        echo "<a class='exec' onclick=\"updateContainer('".addslashes(htmlspecialchars($name))."');\"><span style='white-space:nowrap;'><i class='fa fa-cloud-download fa-fw'></i> "._('apply update')."</span></a>";
      } elseif (!empty($composestack)) {
        echo "<div><span><i class='fa fa-docker fa-fw'/></i> Compose</span></a></div>";
      } else {
        echo "<div><span><i class='fa fa-docker fa-fw'/></i> 3rd Party</span></div>";
      }
      break;
    case 2:
      echo "<div class='advanced'><span class='orange-text' style='white-space:nowrap;'><i class='fa fa-flash fa-fw'></i> "._('rebuild ready')."</span></div>";
      echo "<a class='exec'><span style='white-space:nowrap;'><i class='fa fa-recycle fa-fw'></i> "._('rebuilding')."</span></a>";
      break;
    default:
      if ($ct['Manager'] == "dockerman") {
        echo "<span class='orange-text' style='white-space:nowrap;'><i class='fa fa-unlink'></i> "._('not available')."</span>";
        echo "<div class='advanced'><a class='exec' onclick=\"updateContainer('".addslashes(htmlspecialchars($name))."');\"><span style='white-space:nowrap;'><i class='fa fa-cloud-download fa-fw'></i> "._('force update')."</span></a></div>";
      } elseif (!empty($composestack)) {
        echo "<div><span><i class='fa fa-docker fa-fw'/></i> "._("Compose")."</span></div>";
      } else {
        echo "<div><span><i class='fa fa-docker fa-fw'/></i> "._("3rd Party")."</span></div>";
      }
      break;
    }
  // Check if Tailscale for container is enabled by checking if TShostname is set
  $TS_status = '';
  if (!empty($TShostname)) {
    if ($running) {
      // Get stats from container and check if they are not empty
      $TSstats = tailscale_stats($name);
      if (!empty($TSstats)) {
        // Construct TSinfo from TSstats
        $TSinfo = [];
        if (!$TSstats["Self"]["Online"]) {
          $TSinfo[] = _("Online").": ✕\n"._("Please check the logs")."!";
        } else {
          $TS_version = explode('-', $TSstats["Version"])[0];
          if (!empty($TS_version)) {
            if (!empty($TS_latest_version)) {
              if (version_compare($TS_version, $TS_latest_version, '<')) {
                $TSinfo[] = _("Tailscale").": v".$TS_version." → v".$TS_latest_version." "._("available")."!";
              } else {
                $TSinfo[] = _("Tailscale").": v".$TS_version;
              }
            } else {
              $TSinfo[] = _("Tailscale").": v".$TS_version;
            }
          }
          $TSinfo[] = _("Online").": ✓";
          $TS_DNSName = $TSstats["Self"]["DNSName"] ?? '';
          $TS_dot = strpos($TS_DNSName, '.');
          $TS_HostNameActual = $TS_dot === false ? $TS_DNSName : substr($TS_DNSName, 0, $TS_dot);
          if (strcasecmp($TS_HostNameActual, $TShostname) !== 0 && !empty($TS_DNSName)) {
            $TSinfo[] = _("Hostname").": "._("Real Hostname")." → ".$TS_HostNameActual;
          } else {
            $TSinfo[] = _("Hostname").": ".$TShostname;
          }
          // Map region relay code to cleartext region if TS_derp_list is available
          $TSregion = '';
          if (!empty($TS_derp_list)) {
            foreach ($TS_derp_list['Regions'] as $region) {
              if ($region['RegionCode'] === $TSstats["Self"]["Relay"]) {
                $TSregion = $region['RegionName'];
                break;
              }
            }
            if (!empty($TSregion)) {
              $TSinfo[] = _("DERP Relay").": ".$TSregion;
            } else {
              $TSinfo[] = _("DERP Relay").": ".($TSstats["Self"]["Relay"] ?? '');
            }
          } else {
            $TSinfo[] = _("DERP Relay").": ".($TSstats["Self"]["Relay"] ?? '');
          }
          if (!empty($TSstats["Self"]["TailscaleIPs"])) {
            $TSinfo[] = _("Addresses").": ".implode(', ', $TSstats["Self"]["TailscaleIPs"]);
          }
          if (!empty($TSstats["Self"]["PrimaryRoutes"])) {
            $TSinfo[] = _("Routes").": ".implode(', ', $TSstats["Self"]["PrimaryRoutes"]);
          }
          if ($TSstats["Self"]["ExitNodeOption"] ?? false) {
            $TSinfo[] = _("Is Exit Node").": ✓";
          } else {
            if (!empty($TSstats["ExitNodeStatus"])) {
              $TS_exit_node_status = ($TSstats["ExitNodeStatus"]["Online"] ?? false) ? "✓" : "✕";
              $TS_exit_node_ip = strstr($TSstats["ExitNodeStatus"]["TailscaleIPs"][0] ?? '', '/', true);
              $TSinfo[] = _("Exit Node").": ".$TS_exit_node_ip." | "._("Status").": ".$TS_exit_node_status;
            } else {
              $TSinfo[] = _("Is Exit Node").": ✕";
            }
          }
          if (!empty($TSwebGui)) {
            $TSinfo[] = _("URL").": ".$TSwebGui;
          }
          if (!empty($TSstats["Self"]["KeyExpiry"])) {
            $TS_expiry = new DateTime($TSstats["Self"]["KeyExpiry"]);
            $current_Date = new DateTime();
            $TS_expiry_formatted = $TS_expiry->format('Y-m-d');
            $TS_expiry_diff = $current_Date->diff($TS_expiry);
            if ($TS_expiry_diff->invert) {
              $TSinfo[] = _("Key Expiry").": ✕ "._("Expired! Renew/Disable key expiry!");
            } else {
              $TSinfo[] = _("Key Expiry").": ".$TS_expiry_formatted." (".$TS_expiry_diff->days." days)";
            }
          }
        }
        // Display plain text status so tooltip content cannot be interpreted as markup.
        $TScontent = htmlspecialchars(implode("\n",$TSinfo), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $TS_status = "<br/><div class='TS_tooltip' style='cursor:pointer; display: inline-block;' data-tstitle=\"".$TScontent."\"><img src='/plugins/dynamix.docker.manager/images/tailscale.png' style='height: 1.23em;'> Tailscale</div>";
      } else {
        // Display message to refresh page if Tailscale in the container wasn't maybe ready to get the data
        $TScontent = htmlspecialchars(_("Error gathering Tailscale information from container")."\n"._("Please check the logs and refresh the page"), ENT_QUOTES, 'UTF-8');
        $TS_status = "<br/><div class='TS_tooltip' style='display: inline-block;' data-tstitle=\"".$TScontent."\"><img src='/plugins/dynamix.docker.manager/images/tailscale.png' style='height: 1.23em;'> Tailscale</div>";
      }
    } else {
      // Display message that container isn't running
      $TScontent = htmlspecialchars(_("Container not running"), ENT_QUOTES, 'UTF-8');
      $TS_status = "<br/><div class='TS_tooltip' style='cursor:pointer;display: inline-block;' data-tstitle=\"".$TScontent."\"><img src='/plugins/dynamix.docker.manager/images/tailscale.png' style='height: 1.23em;'> Tailscale</div>";
    }
  }
  echo "<div class='advanced'><i class='fa fa-info-circle fa-fw'></i> ".compress(_($version),12,0)."</div></td>";
  echo "<td style='white-space:nowrap'><span class='docker_readmore'> ".implode('<br>',$networks).$TS_status."</span>".($ct['NetworkLost'] ? network_lost($ct) : '')."</td>";
  echo "<td style='white-space:nowrap'><span class='docker_readmore'> ".implode('<br>',$network_ips)."</span></td>";
  echo "<td style='white-space:nowrap'><span class='docker_readmore'>".implode('<br>',$ports_internal)."</span></td>";
  echo "<td style='white-space:nowrap'><span class='docker_readmore'>".implode('<br>',$ports_external)."</span></td>";
  echo "<td style='word-break:break-all'><span class='docker_readmore'>".implode('<br>',$paths)."</span></td>";
  echo "<td class='advanced'><span class='cpu-$id'>0%</span><div class='usage-disk mm'><span id='cpu-$id' style='width:0'></span><span></span></div>";
  echo "<br><span class='mem-$id'>0 / 0</span></td>";
  if (empty($composestack)) {
    if ($ct['Manager'] == "dockerman") {
      echo "<td><input type='checkbox' id='$id-auto' class='autostart' container='".htmlspecialchars($name)."'".($info['autostart'] ? ' checked':'').">";
    } else {
      echo "<td><i class='fa fa-docker fa-fw'/></i> 3rd Party";
    }
  } else {
    echo "<td><i class='fa fa-docker'/></i> Compose";
  }
  echo "<span id='$id-wait' style='float:right;display:none'>"._('wait')."<input class='wait' container='".htmlspecialchars($name)."' type='number' value='$wait' placeholder='0' title=\""._('seconds')."\"></span></td>";
  echo "<td><div style='white-space:nowrap'>".htmlspecialchars(str_replace('Up',_('Uptime').':',my_lang_log($ct['Status'])))."<div style='margin-top:4px'>"._('Created').": ".htmlspecialchars(my_lang_time($ct['Created']))."</div></div></td></tr>";
}
foreach ($images as $image) {
  if (count($image['usedBy'])) continue;
  $id = $image['Id'];
  $menu = sprintf("onclick=\"addDockerImageContext('%s','%s')\"", $id, implode(',',$image['Tags']));
  echo "<tr class='advanced'><td style='width:220px;padding:8px'>";
  echo "<span class='outer apps'><span id='$id' $menu class='hand'><img src='/webGui/images/disk.png' class='img'></span><span class='inner'>("._('orphan image').")<br><i class='fa fa-square stopped grey-text'></i><span class='state'>"._('stopped')."</span></span></span>";
  echo "</td><td colspan='8'>"._('Image ID').": $id<br>";
  echo implode(', ',$image['Tags']);
  echo "</td><td>"._('Created')." ".htmlspecialchars(_($image['Created'],0))."</td></tr>";
}
echo "\0".implode($docker)."\0".(pgrep('rc.docker')!==false ? 1:0);
?>
