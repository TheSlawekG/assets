import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider, useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useForm } from 'react-hook-form';
import { z } from 'zod';
import { api } from './api';
import { Shopfloor } from './Shopfloor';
import { AssetWorkflow } from './AssetWorkflow';
import { UpcomingWork, apiUrl } from './UpcomingWork';
import { ImportReview } from './ImportReview';
import './style.css';
import './metric.css';
import './metric-status.css';
import './topbar.css';
import './topbar-user.css';
const assetSchema = z.object({ id: z.string(), plant_number: z.string().nullable(), old_plant_number: z.string().nullable(), serial_number: z.string().nullable(), asset_group: z.string().nullable(), description: z.string(), manufacturer: z.string().nullable(), lifecycle_status: z.string(), in_service: z.number(), location_name: z.string().nullable(), sub_location: z.string().nullable(), grid_position: z.string().nullable(), next_due_on: z.string().nullable(), overdue_count: z.union([z.number(), z.string()]).nullable() });
const listSchema = z.object({ items: z.array(assetSchema), page: z.number(), per_page: z.number(), total: z.number() });
const dashboardSchema = z.object({ total_assets: z.union([z.number(),z.string()]), active_assets: z.union([z.number(),z.string()]), overdue: z.union([z.number(),z.string()]).nullable(), due_30: z.union([z.number(),z.string()]).nullable(), no_date: z.union([z.number(),z.string()]).nullable(), open_findings: z.union([z.number(),z.string()]).nullable(), overdue_actions: z.union([z.number(),z.string()]).nullable() });
const importStatusSchema = z.object({ imported: z.boolean(), source_filename: z.string().optional(), unresolved_exceptions: z.number().optional() });
type AssetForm = { description: string; plant_number: string; serial_number: string; asset_group: string; manufacturer: string; location_name: string; sub_location: string; responsible_employee_id: string; lifecycle_status: 'active' | 'decommissioned'; in_service: boolean };
type Employee = { employee_id: number; display_name: string };
type SortKey = 'plant_number' | 'description' | 'asset_group' | 'location' | 'next_due_on' | 'compliance';
const userName = document.querySelector<HTMLMetaElement>('meta[name="assets-user-name"]')?.content ?? 'Employee';
const userRole = document.querySelector<HTMLMetaElement>('meta[name="assets-user-role"]')?.content ?? 'viewer';
const roleLabel = ({ viewer: 'Viewer', asset_editor: 'Asset editor', compliance_manager: 'Compliance manager' } as Record<string, string>)[userRole] ?? userRole;
const isShopfloor = new URLSearchParams(window.location.search).get('view') === 'shopfloor';

function App() {
  const [query, setQuery] = useState(''); const [compliance, setCompliance] = useState(''); const [lifecycle, setLifecycle] = useState<'active'|'decommissioned'>('active'); const [sort, setSort] = useState<SortKey>('description'); const [direction, setDirection] = useState<'asc'|'desc'>('asc'); const [showForm, setShowForm] = useState(false); const [selected, setSelected] = useState<string | null>(null); const loadMore = useRef<HTMLDivElement>(null); const client = useQueryClient();
  const [selectedRecord, setSelectedRecord] = useState('');
  const view = new URLSearchParams(location.search).get('view');
  const register = view !== 'work' && view !== 'import-review' && !isShopfloor;
  const dashboard = useQuery({ queryKey: ['dashboard'], enabled: register, queryFn: async () => dashboardSchema.parse(await api('dashboard')) });
  const employees = useQuery({ queryKey: ['employees'], enabled: register && showForm && userRole !== 'viewer', queryFn: async () => (await api<{employees:Employee[]}>('employees')).employees });
  const importStatus = useQuery({ queryKey: ['import-status'], enabled: register, queryFn: async () => importStatusSchema.parse(await api('import-status')) });
  const assets = useInfiniteQuery({ queryKey: ['assets', query, compliance, lifecycle, sort, direction], enabled: register, initialPageParam: 1, queryFn: async ({pageParam}) => listSchema.parse(await api(`assets?q=${encodeURIComponent(query)}&compliance=${compliance}&lifecycle=${lifecycle}&sort=${sort}&direction=${direction}&page=${pageParam}`)), getNextPageParam: last => last.page * last.per_page < last.total ? last.page + 1 : undefined });
  const form = useForm<AssetForm>({ defaultValues: { lifecycle_status: 'active', in_service: true, description: '', plant_number: '', serial_number: '', asset_group: '', manufacturer: '', location_name: '', sub_location: '', responsible_employee_id: '' } });
  const create = useMutation({ mutationFn: (data: AssetForm) => api('assets', { method: 'POST', body: JSON.stringify(data) }), onSuccess: () => { client.invalidateQueries({ queryKey: ['assets'] }); client.invalidateQueries({ queryKey: ['dashboard'] }); form.reset(); setShowForm(false); } });
  const metrics = dashboard.data;
  const changeSort = (key: SortKey) => { if (key === sort) setDirection(value => value === 'asc' ? 'desc' : 'asc'); else { setSort(key); setDirection('asc'); } };
  const applyMetricFilter = (filter: string) => {
    if (filter) {
      const kind = filter.endsWith('actions') ? 'action' : 'inspection';
      const scope = filter === 'overdue_actions' ? 'overdue' : filter === 'open_actions' ? '' : filter;
      location.assign('/?'+new URLSearchParams({view:'work',kind,scope}));
    } else {
      setLifecycle('active');
      setCompliance('');
    }
  };
  const assetItems = assets.data?.pages.flatMap(result => result.items) ?? []; const totalAssets = assets.data?.pages[0]?.total;
  useEffect(() => { const target=loadMore.current; if(!target || !assets.hasNextPage) return; const observer=new IntersectionObserver(([entry])=>{if(entry.isIntersecting&&!assets.isFetchingNextPage)assets.fetchNextPage();},{rootMargin:'300px'});observer.observe(target);return()=>observer.disconnect(); }, [assets.hasNextPage,assets.isFetchingNextPage,assets.fetchNextPage]);
  const listTitle = compliance === 'overdue' ? 'Overdue Inspections' : compliance === 'due_30' ? 'Inspections Due Within 30 Days' : compliance === 'no_date' ? 'Assets With No Inspection Date' : compliance === 'open_actions' ? 'Open Actions' : compliance === 'overdue_actions' ? 'Overdue Actions' : lifecycle === 'active' ? 'Live Asset List' : 'Decommissioned Assets';
  if (isShopfloor) return <><Topbar shopfloor/><main className="office shopfloor-page" style={{ paddingTop: '14px' }}><Shopfloor canEdit={userRole === 'asset_editor' || userRole === 'compliance_manager'}/></main></>;
  if (view === 'work' || view === 'import-review') return <><Topbar/><main className="office">
    {view === 'work' ? <UpcomingWork canManage={userRole !== 'viewer'} openAsset={(id,record)=>{setSelected(id);setSelectedRecord(record);}}/>
      : userRole === 'compliance_manager' ? <ImportReview/> : <p>Compliance manager access is required.</p>}
    {selected && <AssetWorkflow id={selected} record={selectedRecord} role={userRole} close={()=>setSelected(null)}/>}
  </main></>;
  return <><Topbar/><main className="office">
    <section className="metrics" aria-label="Compliance summary">
      <Metric label="Active assets" description="Active assets in the live register." value={metrics?.active_assets} onClick={()=>applyMetricFilter('')}/><Metric label="Overdue inspections" description="Inspection requirements with a normal next-due date before today." danger value={metrics?.overdue} onClick={()=>applyMetricFilter('overdue')}/><Metric label="Due within 30 days" description="Inspection requirements due today or within the next 30 days." warning value={metrics?.due_30} onClick={()=>applyMetricFilter('due_30')}/><Metric label="Open actions" description="Corrective actions that remain open, including overdue actions." warning value={metrics?.open_findings} onClick={()=>applyMetricFilter('open_actions')}/><Metric label="Overdue actions" description="Open corrective actions with a target date before today." danger value={metrics?.overdue_actions} onClick={()=>applyMetricFilter('overdue_actions')}/>
    </section>
    <section className="register-card"><div className="toolbar"><div><h2>{listTitle}</h2><div className="work-buttons"><a href="/?view=work">Upcoming work</a><a href={apiUrl('exports/assets',new URLSearchParams({q:query,compliance,lifecycle,sort,direction}).toString())}>Download Excel</a></div><p>{totalAssets !== undefined ? `${totalAssets.toLocaleString()} records` : 'Loading register…'}</p></div><div className="controls"><input aria-label="Search assets" placeholder="Search plant no., serial, description…" value={query} onChange={e=>setQuery(e.target.value)}/><select aria-label="Lifecycle filter" value={lifecycle} onChange={e=>setLifecycle(e.target.value as 'active'|'decommissioned')}><option value="active">Active assets</option><option value="decommissioned">Decommissioned assets</option></select><select aria-label="Compliance filter" value={compliance} onChange={e=>setCompliance(e.target.value)}><option value="">All compliance</option><option value="overdue">Overdue inspections</option><option value="due_30">Due within 30 days</option><option value="no_date">No inspection date</option><option value="open_actions">Open actions</option><option value="overdue_actions">Overdue actions</option></select><button onClick={()=>setShowForm(true)}>Add asset</button></div></div>
    {importStatus.data?.imported && Number(importStatus.data.unresolved_exceptions || 0) > 0 && <p className="error">{importStatus.data.unresolved_exceptions} imported work items need an asset assignment review. {userRole === 'compliance_manager' && <a href="/?view=import-review">Review findings</a>}</p>}
    {assets.isError ? <p className="error">{assets.error.message}</p> : <><section className="table-wrap"><table><thead><tr><SortHeader label="Plant no." field="plant_number" sort={sort} direction={direction} onSort={changeSort}/><SortHeader label="Description" field="description" sort={sort} direction={direction} onSort={changeSort}/><SortHeader label="Group" field="asset_group" sort={sort} direction={direction} onSort={changeSort}/><SortHeader label="Location" field="location" sort={sort} direction={direction} onSort={changeSort}/><SortHeader label="Next due" field="next_due_on" sort={sort} direction={direction} onSort={changeSort}/><SortHeader label="Compliance" field="compliance" sort={sort} direction={direction} onSort={changeSort}/></tr></thead><tbody>{assetItems.map(asset=><tr key={asset.id} className="clickable" onClick={()=>setSelected(asset.id)}><td>{asset.plant_number || asset.old_plant_number || '—'}</td><td><strong>{asset.description}</strong><small>{asset.serial_number || ''}</small></td><td>{asset.asset_group || '—'}</td><td>{[asset.location_name,asset.sub_location,asset.grid_position].filter(Boolean).join(' · ') || '—'}</td><td>{asset.next_due_on || 'Not recorded'}</td><td>{Number(asset.overdue_count || 0)>0 ? <span className="pill danger">Overdue</span> : asset.next_due_on ? <span className="pill ok">Tracked</span> : <span className="pill">No date</span>}</td></tr>)}</tbody></table></section><div className="infinite-sentinel" ref={loadMore} aria-live="polite">{assets.isFetchingNextPage ? 'Loading more assets…' : assets.hasNextPage ? 'Scroll to load more assets' : totalAssets ? `All ${totalAssets.toLocaleString()} assets loaded` : ''}</div></>}
    </section>
    {showForm && <div className="modal" role="dialog" aria-modal="true" aria-label="Add asset"><form onSubmit={form.handleSubmit(data=>create.mutate(data))}><h2>Add asset</h2><label>Description *<input {...form.register('description',{required:true,maxLength:500})}/></label><label>Plant number<input {...form.register('plant_number')}/></label><label>Serial number<input {...form.register('serial_number')}/></label><label>Group<input {...form.register('asset_group')}/></label><label>Manufacturer<input {...form.register('manufacturer')}/></label><label>Location<input {...form.register('location_name')}/></label><label>Sub-location<input {...form.register('sub_location')}/></label><label>Responsible person<select {...form.register('responsible_employee_id')}><option value="">Unassigned</option>{employees.data?.map(employee=><option key={employee.employee_id} value={employee.employee_id}>{employee.display_name}</option>)}</select></label><label><input type="checkbox" {...form.register('in_service')}/> In service</label>{create.error && <p className="error">{create.error.message}</p>}<div className="actions"><button type="button" className="secondary" onClick={()=>setShowForm(false)}>Cancel</button><button disabled={create.isPending}>{create.isPending?'Saving…':'Save asset'}</button></div></form></div>}
    {selected && <AssetWorkflow id={selected} role={userRole} close={()=>setSelected(null)}/>}
  </main></>;
}
function Topbar({shopfloor = false}:{shopfloor?:boolean}) { return <header className="topbar"><a className="brand-link" href="/"><img src="/gcuk.svg" alt="Guala Closures UK"/></a><div><h1>Assets</h1><p>Live asset register and compliance</p></div><a className="topbar-map" href={shopfloor ? '/' : '/?view=shopfloor'} aria-label={shopfloor ? 'Return to asset register' : 'Open shopfloor map'} title={shopfloor ? 'Asset register' : 'Shopfloor map'}>{shopfloor ? <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m10.5 19.5-7.5-7.5m0 0 7.5-7.5M3 12h18"/></svg> : <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 3-6 3v15l6-3 6 3 6-3V3l-6 3-6-3Z"/><path d="M9 3v15M15 6v15"/></svg>}</a><span className="topbar-context"><span>{userName}</span><small>{roleLabel}</small></span></header>; }
function Metric({label,description,value,danger,warning,onClick}:{label:string;description:string;value:string|number|null|undefined;danger?:boolean;warning?:boolean;onClick:()=>void}) { return <article className={danger?'danger-card':warning?'warning-card':''}><button className="metric-button" onClick={onClick} aria-label={`Show ${label.toLowerCase()}`}><span className="metric-label">{label}<span className="metric-info" title={description} aria-label={description}>i</span></span><strong>{value ?? '—'}</strong></button></article>; }
function SortHeader({label,field,sort,direction,onSort}:{label:string;field:SortKey;sort:SortKey;direction:'asc'|'desc';onSort:(field:SortKey)=>void}) { const active = sort === field; return <th aria-sort={active ? (direction === 'asc' ? 'ascending' : 'descending') : 'none'}><button className="sort-button" onClick={()=>onSort(field)}>{label}<span aria-hidden="true">{active ? (direction === 'asc' ? ' ▲' : ' ▼') : ' ↕'}</span></button></th>; }
createRoot(document.getElementById('root')!).render(<QueryClientProvider client={new QueryClient()}><App/></QueryClientProvider>);
