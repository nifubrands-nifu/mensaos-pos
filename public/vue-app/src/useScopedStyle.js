// Mentor POS — scoped style helper (Vue app)
//
// There's no SFC compiler here (no build step), so Vue's usual
// <style scoped> isn't available. Several original pages reused the
// same class names (e.g. every screen had its own unrelated `.app`
// wrapper) which would collide if every view's CSS just landed in
// one global stylesheet. Instead, each view ships its own CSS as a
// plain string and injects it as a <style> tag scoped to that view's
// mount/unmount — so only one view's rules exist in the document at
// a time, exactly mirroring how each was its own isolated HTML page
// before.

const injected = new Map();

export function useScopedStyle(id, cssText) {
  return {
    mount() {
      if (injected.has(id)) return;
      const tag = document.createElement('style');
      tag.id = `view-style-${id}`;
      tag.textContent = cssText;
      document.head.appendChild(tag);
      injected.set(id, tag);
    },
    unmount() {
      const tag = injected.get(id);
      if (tag) {
        tag.remove();
        injected.delete(id);
      }
    },
  };
}
