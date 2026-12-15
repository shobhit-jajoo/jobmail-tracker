// Remembers the user's resume ON THIS COMPUTER ONLY. Nothing is stored on the server: when a mail is sent,
// the file is read here and passes through the API straight to Gmail.
//
// A web page can't open a file by its path (C:\...\resume.pdf); browsers forbid that. So:
// - Chrome / Edge (File System Access API): we keep a *file handle* in IndexedDB. It points to the file on disk,
//   so the newest version of the resume is read every time. The browser may ask once per visit to allow reading it.
// - Firefox / Safari: no file handles, so a copy of the file is kept in this browser's IndexedDB.

const DB = 'jobmail';
const STORE = 'resume';
const ACCEPT = {
  'application/pdf': ['.pdf'],
  'application/vnd.openxmlformats-officedocument.wordprocessingml.document': ['.docx'],
  'application/msword': ['.doc'],
  'text/plain': ['.txt'],
};
export const RESUME_ACCEPT = '.pdf,.doc,.docx,.txt';
export const MAX_BYTES = 5 * 1024 * 1024;
export const supportsHandles = typeof window !== 'undefined' && 'showOpenFilePicker' in window;

function db() {
  return new Promise((resolve, reject) => {
    const req = indexedDB.open(DB, 1);
    req.onupgradeneeded = () => req.result.createObjectStore(STORE);
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

async function tx(mode, fn) {
  const d = await db();
  return new Promise((resolve, reject) => {
    const t = d.transaction(STORE, mode);
    const req = fn(t.objectStore(STORE));
    t.oncomplete = () => resolve(req?.result);
    t.onerror = () => reject(t.error);
  });
}

const check = (file) => {
  if (file.size > MAX_BYTES) throw new Error('The resume must be under 5 MB.');
  return file;
};

/** Plain file dialog (fallback, and for one-off files). Resolves null when cancelled. */
export function chooseFile(accept = RESUME_ACCEPT) {
  return new Promise((resolve) => {
    const input = document.createElement('input');
    input.type = 'file';
    input.accept = accept;
    input.onchange = () => resolve(input.files[0] || null);
    input.addEventListener('cancel', () => resolve(null));
    input.click();
  });
}

/** Lets the user pick their resume and remembers it for this user on this computer. Returns the File (or null). */
export async function pickResume(userId) {
  if (supportsHandles) {
    let handle;
    try {
      [handle] = await window.showOpenFilePicker({ types: [{ description: 'Resume', accept: ACCEPT }], multiple: false });
    } catch (e) {
      if (e.name === 'AbortError') return null;
      throw e;
    }
    const file = check(await handle.getFile());
    await tx('readwrite', (s) => s.put({ kind: 'handle', handle, name: file.name, saved_at: Date.now() }, userId));
    return file;
  }
  const file = await chooseFile();
  if (!file) return null;
  check(file);
  await tx('readwrite', (s) => s.put({ kind: 'copy', blob: file, name: file.name, type: file.type, saved_at: Date.now() }, userId));
  return file;
}

/** { name, kind: 'handle' | 'copy', saved_at } or null. */
export async function savedResume(userId) {
  try {
    const r = await tx('readonly', (s) => s.get(userId));
    return r ? { name: r.name, kind: r.kind, saved_at: r.saved_at } : null;
  } catch {
    return null;
  }
}

/**
 * Reads the remembered resume as a File. Call it straight from a click/submit handler: Chrome may need to
 * ask the user for permission again, which only works during a user gesture.
 */
export async function loadResume(userId) {
  const r = await tx('readonly', (s) => s.get(userId));
  if (!r) throw new Error('No resume saved on this computer. Choose it first.');
  if (r.kind === 'copy') return new File([r.blob], r.name, { type: r.type });
  let perm = await r.handle.queryPermission({ mode: 'read' });
  if (perm !== 'granted') perm = await r.handle.requestPermission({ mode: 'read' });
  if (perm !== 'granted') throw new Error('Allow the browser to read your resume file, or choose it again.');
  try {
    return check(await r.handle.getFile());
  } catch (e) {
    if (e.name === 'NotFoundError') throw new Error(`"${r.name}" was moved or deleted on this computer. Choose it again.`);
    throw e;
  }
}

export async function forgetResume(userId) {
  await tx('readwrite', (s) => s.delete(userId));
}
