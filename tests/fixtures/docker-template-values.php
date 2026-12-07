<?php
function templatePost($extra = '', $postArgs = '', $value = 'plain', $default = 'fallback', $target = 'DEMO') {
  $post = array_fill_keys([
    'contName','contRepository','contRegistry','contNetwork','contMyIP',
    'contShell','contSupport','contProject','contReadMe','contOverview',
    'contCategory','contWebUI','contTemplateURL','contIcon','contCPUset',
    'contDonateText','contDonateLink','contRequires','TSstatedir',
  ], '');
  $post['contName'] = 'value-test';
  $post['contRepository'] = 'example';
  $post['contNetwork'] = 'bridge';
  $post['contExtraParams'] = $extra;
  $post['contPostArgs'] = $postArgs;
  $post['confName'] = ['Demo'];
  $post['confTarget'] = [$target];
  $post['confDefault'] = [$default];
  $post['confValue'] = [$value];
  $post['confMode'] = [''];
  $post['confDescription'] = ['Example'];
  $post['confType'] = ['Variable'];
  $post['confDisplay'] = ['always'];
  $post['confRequired'] = ['false'];
  $post['confMask'] = ['false'];
  return $post;
}

function templateXml($extra = '', $postArgs = '', $value = 'plain', $default = 'fallback', $target = 'DEMO') {
  return postToXML(templatePost($extra, $postArgs, $value, $default, $target));
}
