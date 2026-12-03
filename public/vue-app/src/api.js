// Mentor POS — API helper (Vue app)
//
// Every screen in the original static build followed the same rule:
// try the real PHP endpoint, and if it's unreachable or the response
// isn't JSON (no server running, previewing over file://, CDN blocked,
// whatever), fall back to local demo data instead of breaking the UI.
// This wrapper centralizes that so components don't repeat it.
//
// IMPORTANT: paths are absolute ("/api/...") rather than relative,
// because this app can be opened from any nested folder depth
// (e.g. /vue-app/index.html) while /api/* lives at the project
// root. Serve the whole mentor-pos folder from one PHP server
// (see database/README-backend.md) so "/api/..." resolves correctly.

export async function apiGet(path) {
  return request(path, { method: 'GET' });
}

export async function apiPost(path, body) {
  return request(path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body || {}),
  });
}

async function request(path, options) {
  try {
    const res = await fetch(path, options);
    const contentType = res.headers.get('content-type') || '';
    if (!contentType.includes('application/json')) {
      return { ok: false, unreachable: true, status: res.status };
    }
    const data = await res.json();
    data._httpStatus = res.status;
    return data;
  } catch (err) {
    return { ok: false, unreachable: true, error: String(err) };
  }
}
