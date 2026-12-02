require('../cms/assets/editor-state.js');

const state = globalThis.PagecoreEditorState.create();
const first = state.beginPreview();
const second = state.beginPreview();
if (!first.signal.aborted || !state.isCurrentPreview(second.generation) || state.isCurrentPreview(first.generation)) {
  throw new Error('Preview generation cancellation contract failed.');
}

state.adjustInsertions('Before after');
const preserved = state.trackInsertion(12);
const replaced = state.trackInsertion(3);
state.adjustInsertions('A new prefix after', { start: 0, end: 7 });
if (preserved.offset !== 18 || replaced.offset !== null) {
  throw new Error('Upload insertion tracking did not shift or invalidate anchors after an edit.');
}
state.releaseInsertion(preserved);
state.releaseInsertion(replaced);

state.adjustInsertions('aaaa');
const repeated = state.trackInsertion(2);
state.adjustInsertions('aaaaa', { start: 0, end: 0, inputType: 'insertText' });
if (repeated.offset !== 3) throw new Error('Insertion offset ignored the actual typing location in repeated text.');
state.adjustInsertions('aaaaaa', { start: 0, end: 1, inputType: 'insertFromPaste' });
if (repeated.offset !== 4) throw new Error('Pasting over a selection did not shift the insertion offset.');
state.adjustInsertions('aaaaa', { start: 1, end: 1, inputType: 'deleteContentBackward' });
if (repeated.offset !== 3) throw new Error('Backspace in repeated text did not shift the insertion offset.');
state.adjustInsertions('aaaa', { start: 1, end: 1, inputType: 'deleteContentForward' });
if (repeated.offset !== 2) throw new Error('Forward delete in repeated text did not shift the insertion offset.');
state.adjustInsertions('aaaaa', { start: 0, end: 0, inputType: 'historyUndo' });
if (repeated.offset !== null) throw new Error('An unknown edit range retained a guessed insertion offset.');

const mismatched = state.trackInsertion(1);
state.adjustInsertions('aaaab', { start: 0, end: 1, inputType: 'insertText' });
if (mismatched.offset !== null) throw new Error('An edit outside the reported range retained a guessed insertion offset.');

const order = [];
Promise.all([
  state.enqueueUpload(async () => { await new Promise(resolve => setTimeout(resolve, 15)); order.push('first'); }),
  state.enqueueUpload(async () => { order.push('second'); }),
  state.enqueueUpload(async () => { order.push('third'); })
]).then(() => {
  if (order.join(',') !== 'first,second,third') { throw new Error('Upload queue reordered selections.'); }
  console.log('Editor state checks passed.');
}).catch(error => { console.error(error); process.exitCode = 1; });
