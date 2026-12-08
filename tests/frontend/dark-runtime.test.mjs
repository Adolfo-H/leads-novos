import {test} from 'node:test';
import assert from 'node:assert/strict';
import {browser,styled} from './browser-fixture.mjs';
function setup(){const b=browser();b.run('public/js/ec-dark-runtime.js');return {...b, runtime:b.window.EcDarkRuntime};}
test('layers merge with deterministic priority and write each property once',()=>{
    const b=setup(), n=styled({color:['original','']});
    b.runtime.register('last',20,add=>add(n,{color:'green'}));
    b.runtime.register('first',10,add=>add(n,{color:'red','border-color':'blue'}));
    assert.equal(b.frames.size,1);b.tick();assert.deepEqual(n.value('color'),['green','important']);assert.equal(n.writes(),2);
    b.runtime.refresh();b.tick();assert.equal(n.writes(),2);
});
test('deselection removes properties no longer matched while retaining the base layer',()=>{
    const b=setup(),n=styled({'background-color':['orange','']});let selected=true;
    b.runtime.register('base',10,add=>add(n,{'border-color':'blue'}));
    b.runtime.register('selected',20,add=>{if(selected)add(n,{'background-color':'green','border-color':'green'});});
    b.tick();selected=false;b.runtime.refresh();b.tick();assert.deepEqual(n.value('background-color'),['orange','']);assert.deepEqual(n.value('border-color'),['blue','important']);
});
test('switching theme restores exact original values and priorities',()=>{
    const b=setup(),n=styled({color:['pink','important'],width:['30px','']});b.runtime.register('x',1,add=>add(n,{color:'red',opacity:'1'}));b.tick();b.appearance('light');b.window.emit('ec-appearance-changed');b.tick();assert.deepEqual(n.value('color'),['pink','important']);assert.equal(n.value('opacity'),undefined);assert.deepEqual(n.value('width'),['30px','']);
});
test('external morph values are preserved when removing a managed style',()=>{
    const b=setup(),n=styled({color:['pink','']});let selected=true;b.runtime.register('x',1,add=>{if(selected)add(n,{color:'red'});});b.tick();n.style.setProperty('color','blue','');selected=false;b.runtime.refresh();b.tick();assert.deepEqual(n.value('color'),['blue','']);
});
test('external morph changes become new original even if still matched',()=>{
    const b=setup(),n=styled({color:['pink','']});b.runtime.register('x',1,add=>add(n,{color:'red'}));b.tick();n.style.setProperty('color','blue','');b.runtime.refresh();b.tick();b.appearance('system');b.runtime.flush();assert.deepEqual(n.value('color'),['blue','']);
});
test('detached elements lose managed styles and do not retain stale appearance',()=>{
    const b=setup(),n=styled();b.runtime.register('x',1,add=>add(n,{color:'red'}));b.tick();n.isConnected=false;b.runtime.flush();assert.equal(n.value('color'),undefined);
});
test('CSSOM canonicalized color does not trigger redundant writes',()=>{
    const b=setup(),n=styled();b.runtime.register('x',1,add=>add(n,{color:'#ffffff'}));b.tick();b.runtime.refresh();b.tick();assert.equal(n.writes(),1);assert.deepEqual(n.value('color'),['rgb(255, 255, 255)','important']);
});
test('both original scripts register in one runtime, no duplicated observers/listeners',()=>{
    const b=setup();b.run('public/js/ec-dark-final.js');b.run('public/js/ec-ui-hardfix.js');b.run('public/js/ec-dark-runtime.js');b.run('public/js/ec-dark-final.js');b.run('public/js/ec-ui-hardfix.js');b.tick();assert.equal(b.observers.length,1);assert.equal(b.document.count('livewire:navigated'),1);assert.equal(b.window.EcDarkFixV71.check().mode,'dark');assert.equal(b.window.ProspectorDarkA2415.check().painted,0);
});
