import vm from 'node:vm';
import {readFileSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
export const project = fileURLToPath(new URL('../../', import.meta.url));
export function events(object = {}) {
    const handlers = new Map();
    return Object.assign(object, {
        addEventListener(name, fn) { if (!handlers.has(name)) handlers.set(name, []); handlers.get(name).push(fn); },
        emit(name, event = {}) { for (const fn of handlers.get(name) || []) fn(event); },
        count(name) { return (handlers.get(name) || []).length; },
    });
}
export function browser(overrides = {}) {
    const frames = new Map(), observers = [], store = new Map(), assignments = [], scrolls = [];
    let id = 0;
    let dark = true, appearance = 'dark';
    const html = {classList: {contains: c => dark && c === 'dark'}, getAttribute: () => appearance};
    const document = events({documentElement: html, readyState:'complete', querySelector: () => null, querySelectorAll: () => []});
    const window = events({location:new URL('https://example.test/leads?priority=high&page=2'), scrollY:450,
        sessionStorage:{getItem:k=>store.get(k)??null,setItem:(k,v)=>store.set(k,v),removeItem:k=>store.delete(k)},
        scrollTo:opts=>scrolls.push(opts),requestAnimationFrame: fn=>{frames.set(++id,fn); return id;},cancelAnimationFrame: n=>frames.delete(n)});
    function navigate(url) { window.location = new URL(url, window.location.origin); window.location.assign = value => assignments.push(value); }
    navigate(window.location.href);
    class Observer {
        constructor(fn) { this.callback=fn; this.records=[]; observers.push(this); }
        observe(_root, opts) { this.options=opts; }
        takeRecords(){return this.records.splice(0);}
    }
    class Element {}
    const context = vm.createContext({window,document,URL,Element,MutationObserver:Observer,requestAnimationFrame:window.requestAnimationFrame,cancelAnimationFrame:window.cancelAnimationFrame,getComputedStyle:()=>({backgroundColor:'rgb(0, 0, 0)'}),...overrides});
    return {window,document,store,frames,observers,assignments,scrolls,Element,navigate,
        appearance(value){appearance=value;dark=value==='dark';},
        run(path){vm.runInContext(readFileSync(new URL('../../'+path,import.meta.url),'utf8'),context,{filename:path});},
        tick(){const list=[...frames.values()];frames.clear();list.forEach(fn=>fn());},
        mutate(records){for(const o of observers)o.callback(records);}
    };
}
export function styled(initial = {}) {
    const properties = new Map(Object.entries(initial));
    let writes = 0;
    return {isConnected:true,style:{getPropertyValue:key=>properties.get(key)?.[0]||'',getPropertyPriority:key=>properties.get(key)?.[1]||'',
        setProperty(key,value,priority){writes++;properties.set(key,[value === '#ffffff'?'rgb(255, 255, 255)':value,priority]);},removeProperty(key){writes++;properties.delete(key);}},
        value:key=>properties.get(key),writes:()=>writes};
}
