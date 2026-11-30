'use strict';

const assert = require('node:assert/strict');
const canvas = require('../assets/recipe-canvas.js');
const config = {referenceType: 'post', referenceId: 25};
const node = () => ({closest: () => null});
const body = node();
const excerpt = node();
const selectors = {
  'main .brz-root__container': [node()],
  'main .brz-root__container .brz-wp-post-content': [body],
  'main .brz-root__container .brz-wp-post-excerpt': [excerpt],
  '.entry-content': [node()],
};
const document = {querySelectorAll: selector => selectors[selector] || []};
function locate(control) {
  return canvas.locate(document, {locator: {strategy: 'core', control_path: [control], reference_id: 25}}, config);
}
assert.equal(locate('content').node, body);
assert.equal(locate('excerpt').node, excerpt);
selectors['main .brz-root__container .brz-wp-post-content'] = [];
assert.equal(locate('content'), null);
selectors['main .brz-root__container .brz-wp-post-content'] = [body, node()];
assert.equal(locate('content'), null);
const question = node();
const answer = node();
const row = {
  classList: {contains: () => false},
  querySelectorAll: selector => ({':scope > .bim-question': [question], ':scope > .bim-answer': [answer]})[selector] || [],
};
const group = {querySelectorAll: selector => selector === ':scope > .bim-item' ? [row] : []};
const widget = {...node(), querySelectorAll: selector => selector === '.best4u-im-faq' ? [group] : []};
const faqSelector = 'main .brz-root__container [data-brz-custom-id="faq1"]';
selectors[faqSelector] = [widget];
function faq(part, index) {
  return canvas.locate(document, {locator: {strategy: 'brizy', node_id: 'faq1', reference_id: 25, part, index}}, config);
}
assert.equal(faq('question', 0).node, question);
assert.equal(faq('answer', 0).owner, answer);
assert.equal(faq('answer', 1), null);
selectors[faqSelector] = [widget, widget];
assert.equal(faq('question', 0), null);
console.log('PASS Brizy native body, excerpt, missing and ambiguous widgets');
