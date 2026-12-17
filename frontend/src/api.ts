export const api = async <T,>(path: string, init?: RequestInit): Promise<T> => {
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
  const [route, query = ''] = path.split('?', 2);
  const headers = new Headers(init?.headers);
  headers.set('X-CSRF-Token', csrf);
  if (!(init?.body instanceof FormData) && !headers.has('Content-Type')) headers.set('Content-Type', 'application/json');
  const response = await fetch(`/api/index.php?path=${encodeURIComponent(route)}${query ? `&${query}` : ''}`, { ...init, headers });
  const data = response.status === 204 ? null : await response.json().catch(() => {
    if (response.status === 413) throw new Error('The file exceeds the permitted size.');
    throw new Error('The server could not complete the request.');
  });
  if (!response.ok) throw new Error(data?.error ?? 'Request failed.');
  return data as T;
};
