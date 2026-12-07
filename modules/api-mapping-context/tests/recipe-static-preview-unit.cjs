'use strict';
const assert = require('node:assert/strict');
const {prepareStaticLayout} = require('../assets/recipe-canvas.js');
function node(css = {}, parent = null, excluded = false) {
  const properties = {}, attrs = {};
  return {parentElement: parent, css, excluded, clientHeight: 800, scrollHeight: 2000,
    style: {setProperty(key, value, priority) {properties[key] = value; assert.equal(priority, 'important');}}, properties,
    getBoundingClientRect: () => ({width: 1200, height: 800}),
    closest() {return this.excluded || (this.parentElement && this.parentElement.closest()) ? this : null;},
    getAttribute: key => attrs[key], setAttribute(key, value) {attrs[key] = value;}, querySelectorAll: () => []};
}
const html = node(), body = node({}, html), shell = node({position:'fixed',overflowY:'hidden'},body), main = node({},shell);
const reveal = node({opacity:'0',display:'block'}, main), visible = node({opacity:'1',display:'block'},main);
const responsive = node({opacity:'0',display:'none'},main), hidden = node({opacity:'0',display:'block'},main,true);
const hiddenParent = node({visibility:'hidden'},main), hiddenChild = node({opacity:'0',visibility:'hidden',display:'block'},hiddenParent);
const dialog = node({position:'fixed',overflowY:'hidden'},body,true), dialogMain = node({},dialog);
const doc = {documentElement:html,body,querySelectorAll:() => [main,dialogMain]};
main.querySelectorAll = () => [reveal,visible,responsive,hidden,hiddenChild];
const win = {innerWidth:1200,innerHeight:800,getComputedStyle:element => element.css};
assert.equal(prepareStaticLayout(win,doc),2);
assert.equal(shell.properties.position,'relative');assert.equal(shell.properties.height,'auto');assert.equal(shell.properties.overflow,'visible');
assert.equal(html.properties['overflow-y'],'auto');assert.equal(reveal.properties.opacity,'1');
for (const protectedNode of [visible,responsive,hidden,hiddenChild,dialog]) assert.deepEqual(protectedNode.properties,{});
shell.css.position='relative';
assert.equal(prepareStaticLayout(win,doc),0,'The fallback must be idempotent.');
const small = node({position:'fixed',overflowY:'hidden'},body);small.getBoundingClientRect=()=>({width:300,height:300});
const smallMain = node({},small);doc.querySelectorAll=()=>[smallMain];
assert.equal(prepareStaticLayout(win,doc),0,'Small widgets must not be stretched.');
shell.css.position='fixed';shell.scrollHeight=shell.clientHeight;main.querySelectorAll=()=>[];doc.querySelectorAll=()=>[main];
assert.equal(prepareStaticLayout(win,doc),0,'Ordinary non-overflowing content must retain layout.');
shell.scrollHeight=2000;shell.css.position='static';
assert.equal(prepareStaticLayout(win,doc),0,'Normal document flow remains unchanged.');
shell.css.position='fixed';main.css.display='none';
assert.equal(prepareStaticLayout(win,doc),0,'A responsive-hidden main must stay hidden.');
console.log('PASS static preview scrolling/reveal and hidden/responsive/menu regressions');

// Elementor Canvas renders its page root directly, without a main or article wrapper.
const canvasRoot = node({}, body), animatedContent = node({visibility:'hidden',opacity:'1',display:'block'},canvasRoot);
canvasRoot.querySelectorAll = selector => selector.includes('[class*="invisible"]') ? [animatedContent] : [];
const canvasDoc = {documentElement:html,body,querySelectorAll:selector => selector.includes('[data-elementor-type="wp-page"]') ? [canvasRoot] : []};
assert.equal(prepareStaticLayout(win,canvasDoc),1,'Elementor Canvas page roots reveal animated content.');
assert.equal(animatedContent.properties.visibility,'visible');
assert.equal(prepareStaticLayout(win,canvasDoc),0,'Canvas reveal is idempotent.');

const textRoot = node({}, body);
const scrollText = node({opacity:'0',display:'block',transform:'matrix(1, 0, 0, 1, -50, 0)',transitionDuration:'0.45s'}, textRoot);
const deliberatelyHidden = node({opacity:'0',display:'block',transform:'none',transitionDuration:'0s'}, textRoot);
const closedAnswer = node({opacity:'0',display:'block',transform:'none',transitionDuration:'0.4s'}, textRoot);
closedAnswer.getBoundingClientRect = () => ({width:600,height:0});
textRoot.querySelectorAll = selector => selector.startsWith('h1,') ? [scrollText,deliberatelyHidden,closedAnswer] : [];
const textDoc = {documentElement:html,body,querySelectorAll:() => [textRoot]};
assert.equal(prepareStaticLayout(win,textDoc),1,'Content-named scroll animations reveal their sized text.');
assert.equal(scrollText.properties.opacity,'1');
assert.deepEqual(deliberatelyHidden.properties,{});
assert.deepEqual(closedAnswer.properties,{});

const photoRoot = node({}, body);
const photoUrl = 'https://example.test/treatment.jpg';
function lazyPhoto(background) {
    const photo = node({}, photoRoot);
    photo.style = {backgroundImage:background, setProperty(key,value) {photo.properties[key] = value;}};
    photo.children = [];
    photo.textContent = 'Treatment';
    photo.setAttribute('data-bg', photoUrl);
    return photo;
}
const placeholder = lazyPhoto('url("data:image/svg+xml,%3Csvg%20viewBox=%220%200%20500%20300%22%3E%3C/svg%3E")');
const artwork = lazyPhoto('url("data:image/svg+xml,%3Csvg%3E%3Cpath/%3E%3C/svg%3E")');
const styled = lazyPhoto('url("data:image/svg+xml,%3Csvg%20style=%22background:red%22/%3E")');
const existing = lazyPhoto('url("https://example.test/other.jpg")');
photoRoot.querySelectorAll = selector => selector.startsWith(':not(img)[data-bg]') ? [placeholder,artwork,styled,existing] : [];
const photoDoc = {documentElement:html,body,baseURI:photoUrl,querySelectorAll:() => [photoRoot]};
assert.equal(prepareStaticLayout(win,photoDoc),1);
assert.equal(placeholder.properties['background-image'],'url("' + photoUrl + '")');
for (const retained of [artwork,styled,existing]) assert.deepEqual(retained.properties,{});
assert.equal(prepareStaticLayout(win,photoDoc),0);
