export const api = async <T,>(path: string, init?: RequestInit): Promise<T> => {
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
  const [route, query = ''] = path.split('?', 2);
  const response = await fetch(`/api/index.php?path=${encodeURIComponent(route)}${query ? `&${query}` : ''}`, { headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, ...(init?.headers ?? {}) }, ...init });
  const data = response.status === 204 ? null : await response.json();
  if (!response.ok) throw new Error(data?.error ?? 'Request failed.');
  return data as T;
};
