const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = readFileSync(path.join(__dirname, '../emhttp/plugins/dynamix.docker.manager/javascript/docker.js'), 'utf8');

function runRebuild(outcome, confirmed = true) {
  const calls = {refresh:[], alerts:[], requests:[], closes:0};
  const state = {buttonDisabled:false, spinnerVisible:false};
  const button = {prop(name, value) { assert.equal(name, 'disabled'); state.buttonDisabled = value; }};
  const spinner = {
    show() { state.spinnerVisible = true; },
    stop() { return this; },
    hide() { state.spinnerVisible = false; }
  };
  function $(selector) {
    if (selector === 'input[type=button]:enabled') return button;
    assert.equal(selector, 'div.spinner.fixed');
    return spinner;
  }
  $.ajax = options => {
    calls.requests.push(options);
    assert.equal(state.buttonDisabled, true);
    assert.equal(state.spinnerVisible, true);
    const request = {
      fail(callback) { if (outcome !== 'success') callback(outcome); return this; },
      always(callback) { callback(); return this; }
    };
    return request;
  };
  function swal(options, callback) {
    if (callback) {
      assert.equal(options.closeOnConfirm,false);
      callback(confirmed);
    } else {
      assert.equal(calls.closes, 1, 'close the loading confirmation before opening an error');
      calls.alerts.push(options);
    }
  }
  swal.close = () => { calls.closes++; };
  vm.runInNewContext(source + '\nrebuildAll();', {
    $, _:value => value, swal, setTimeout:callback => callback(),
    docker:[{name:'demo',update:2},{name:'unchanged',update:0}],
    loadlist(...args) { calls.refresh.push(args); }
  });
  return {calls, state};
}

const rejected = runRebuild({responseJSON:{errors:['demo: Extra Parameters','other: Config #1 Value']}});
assert.equal(rejected.calls.requests[0].data.format, 'json');
assert.equal(rejected.calls.requests[0].data.ct.join(','), 'demo');
assert.deepEqual(rejected.state, {buttonDisabled:false, spinnerVisible:false});
assert.deepEqual(rejected.calls.refresh, [[false,true]]);
assert.equal(rejected.calls.closes, 1);
assert.equal(rejected.calls.alerts[0].html, false);
assert.equal(rejected.calls.alerts[0].text, 'demo: Extra Parameters\nother: Config #1 Value');

const failed = runRebuild({responseText:'Unexpected server page'});
assert.deepEqual(failed.state, {buttonDisabled:false, spinnerVisible:false});
assert.deepEqual(failed.calls.refresh, [[false,true]]);
assert.match(failed.calls.alerts[0].text, /Could not rebuild/);

const successful = runRebuild('success');
assert.deepEqual(successful.calls.refresh, [[false,false]]);
assert.deepEqual(successful.state, {buttonDisabled:false, spinnerVisible:false});
assert.equal(successful.calls.alerts.length, 0);
assert.equal(successful.calls.closes, 1);
const canceled = runRebuild('success', false);
assert.equal(canceled.calls.requests.length, 0);
assert.deepEqual(canceled.state, {buttonDisabled:false, spinnerVisible:false});
console.log('Docker rebuild UI regressions passed.');
