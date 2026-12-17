import type { ReactNode } from 'react';

export type AssetGroup = { name: string; missing: boolean };
export type AssetGroupProps = { group: AssetGroup; groupFilter: ReactNode };

export function readAssetGroup(query: URLSearchParams): AssetGroup {
  const missing = query.get('group_missing') === '1';
  return { name: missing ? '' : query.get('group')?.trim() ?? '', missing };
}

export function assetGroupParams(group: AssetGroup): Record<string, string> {
  if (group.missing) return { group_missing: '1' };
  return group.name ? { group: group.name } : {};
}

export function withAssetGroup(path: string, group: AssetGroup): string {
  const url = new URL(path, location.origin);
  url.searchParams.delete('group');
  url.searchParams.delete('group_missing');
  Object.entries(assetGroupParams(group)).forEach(([key, value]) => url.searchParams.set(key, value));
  return url.pathname + url.search + url.hash;
}

export function AssetGroupFilter({ group, groups, error, onChange, retry }: {
  group: AssetGroup;
  groups: string[];
  error: boolean;
  onChange: (group: AssetGroup) => void;
  retry: () => void;
}) {
  const value = group.missing ? 'missing' : group.name ? 'group:' + group.name : '';
  return <div className="asset-group-filter">
    <label><span>Group</span>
      <select aria-label="Group" value={value} onChange={event => {
        const value = event.target.value;
        onChange({ name: value.startsWith('group:') ? value.slice(6) : '', missing: value === 'missing' });
      }}>
        <option value="">All groups</option>
        <option value="missing">No group</option>
        {group.name && !groups.includes(group.name) && <option value={value}>{group.name}</option>}
        {groups.map(name => <option key={name} value={'group:' + name}>{name}</option>)}
      </select>
    </label>
    {error && <button type="button" className="secondary" onClick={retry}>Retry loading groups</button>}
  </div>;
}
