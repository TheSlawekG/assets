import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { api } from './api';
import { assetGroupParams, withAssetGroup, type AssetGroupProps } from './AssetGroupFilter';
import './work.css';

export const apiUrl = (path: string, query = '') => '/api/index.php?path=' + encodeURIComponent(path) + (query ? '&' + query : '');
export const workUrl = (parameters: Record<string,string> = {}) => '/?' + new URLSearchParams({view:'work',...parameters});
export const dateLabel = (date: string) => new Intl.DateTimeFormat('en-GB', {
  dateStyle: 'medium', timeZone: 'UTC',
}).format(new Date(date + 'T12:00:00Z'));

type Booking = { id: number; booked_for: string; service_type: string };
type Item = {
  id: number; kind: 'inspection' | 'action'; title: string; asset_id: string; asset: string;
  plant_number: string | null; area: string | null; owner_id: number | null; owner: string | null;
  due: string | null; priority: string | null; needs_review: boolean; bookings: Booking[];
};
type Employee = { employee_id: number; display_name: string };
type Work = { items: Item[]; today: string; cutoff: string; areas: string[]; owners: Record<string,string> };

const iso = (date: Date) => date.toISOString().slice(0, 10);
const monthShift = (month: string, difference: number) => {
  const date = new Date(month + '-01T12:00:00Z');
  date.setUTCMonth(date.getUTCMonth() + difference);
  return iso(date).slice(0, 7);
};

export function UpcomingWork({ openAsset, canManage, group, groupFilter }: AssetGroupProps & { openAsset: (id: string, record: string) => void; canManage: boolean }) {
  const initial = new URLSearchParams(location.search);
  const [scope, setScope] = useState(initial.get('scope') ?? 'agenda');
  const [kind, setKind] = useState(initial.get('kind') ?? '');
  const [owner, setOwner] = useState('');
  const [area, setArea] = useState('');
  const [calendar, setCalendar] = useState(initial.get('calendar') === '1');
  const [monthOverride, setMonth] = useState('');
  const [from, setFrom] = useState(initial.get('from') ?? '');
  const [to, setTo] = useState(initial.get('to') ?? '');
  const [dateBy, setDateBy] = useState(initial.get('date_by') === 'booking' ? 'booking' : 'due');
  const scopedAgenda = scope === 'agenda' && dateBy === 'due' && !from && !to;
  const query = new URLSearchParams({ scope: scope === 'agenda' ? '' : scope, kind, owner, area, from, to, date_by:dateBy, ...assetGroupParams(group) });
  const work = useQuery({ queryKey: ['work', query.toString()], queryFn: () => api<Work>('work?' + query) });
  const employees = useQuery({
    queryKey: ['employees'], enabled: canManage,
    queryFn: async () => (await api<{employees: Employee[]}>('employees')).employees,
  });
  const data = work.data;
  const names = new Map(employees.data?.map((employee) => [employee.employee_id, employee.display_name]));
  const month = monthOverride || from.slice(0, 7) || data?.today.slice(0, 7) || '';
  const withinRange = (date: string) => (!from || date >= from) && (!to || date <= to);
  const entries = data?.items.flatMap(item => [
    ...(dateBy === 'due' && item.due && withinRange(item.due) ? [{ date: item.due, item, label: item.kind === 'inspection' ? 'Inspection due' : 'Action due', key: 'due' }] : []),
    ...(dateBy === 'booking' || (!from && !to) ? item.bookings.map(booking => ({ date: booking.booked_for, item, label: 'Booked visit', key: 'booking-' + booking.id })) : []),
  ]).sort((a,b) => a.date.localeCompare(b.date)) ?? [];
  const title = (item: Item) => [item.plant_number, item.asset].filter(Boolean).join(' · ');
  const open = (item: Item) => openAsset(item.asset_id, item.kind + '-' + item.id);
  const exportQuery = new URLSearchParams(query);
  if (calendar && month) exportQuery.set('calendar_month',month);
  else if (scopedAgenda) exportQuery.set('scope','agenda');
  const renderItems = (items: Item[]) => items.length === 0 ? <p>No matching work.</p> : <ul className="work-items">
    {items.map(item => <li key={item.kind + '-' + item.id}>
      <button className="work-link" onClick={() => open(item)}>{title(item)} · {item.title}</button>
      <small>{[item.area, item.due ? (item.due < (data?.today ?? '') ? 'Overdue since ' : 'Due ') + dateLabel(item.due) : 'No date set', item.priority,
        item.owner_id ? names.get(item.owner_id) ?? item.owner ?? 'Employee ' + item.owner_id : item.owner ? item.owner + ' (unlinked)' : 'Unassigned',
        item.needs_review && (item.kind === 'action' ? 'Awaiting review' : 'Needs review')].filter(Boolean).join(' · ')}</small>
      {item.kind === 'inspection' && <small>{item.bookings.filter(b => b.booked_for >= (data?.today ?? '')).map(b => 'Booked ' + dateLabel(b.booked_for)).join(' · ') || 'Not booked'}</small>}
    </li>)}
  </ul>;
  const first = month ? new Date(month + '-01T12:00:00Z') : null;
  const blankDays = first ? (first.getUTCDay() + 6) % 7 : 0;
  const days = first ? new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0)).getUTCDate() : 0;
  const groups = new Map<string, Item[]>();
  const overdue = data?.items.filter(item => item.due && item.due < data.today) ?? [];
  if (data && scopedAgenda) {
    for (const item of data.items) {
      if (item.due && item.due < data.today) continue;
      const dates = [item.due, ...item.bookings.map(booking => booking.booked_for)]
        .filter((date): date is string => !!date && date >= data.today && date <= data.cutoff).sort();
      if (!dates.length) continue;
      const monday = new Date(dates[0] + 'T12:00:00Z');
      monday.setUTCDate(monday.getUTCDate() - (monday.getUTCDay() + 6) % 7);
      const key = iso(monday);
      groups.set(key, [...(groups.get(key) ?? []), item]);
    }
  }
  return <section className="register-card work-panel">
    <div className="detail-head"><h2>Upcoming Work</h2><a href={withAssetGroup('/?view=assets',group)}>Asset List</a></div>
    <div className="work-filters">
      {groupFilter}
      <label>Show<select value={scope} onChange={e => setScope(e.target.value)}>
        <option value="agenda">Next 30 days and overdue</option><option value="">All open work</option>
        <option value="due_30">Due within 30 days</option><option value="overdue">Overdue</option>
        <option value="no_date">No date set</option><option value="unassigned">Unassigned</option>
        <option value="unbooked">Not booked</option><option value="due_unbooked">Due within 30 days and not booked</option>
        <option value="review">Needs review</option><option value="awaiting_review">Actions awaiting review</option>
      </select></label>
      <label>Work type<select aria-label="Work type" value={kind} onChange={e => setKind(e.target.value)}><option value="">All types</option><option value="inspection">Inspections</option><option value="action">Corrective actions</option></select></label>
      <label>Area<select value={area} onChange={e => setArea(e.target.value)}><option value="">All areas</option>{area && !data?.areas.includes(area) && <option>{area}</option>}{data?.areas.map(value => <option key={value}>{value}</option>)}</select></label>
      <label>Owner<select value={owner} onChange={e => setOwner(e.target.value)}><option value="">All owners</option><option value="mine">My work</option>{owner && owner !== 'mine' && !data?.owners[owner] && <option value={owner}>{names.get(Number(owner)) ?? 'Employee '+owner}</option>}{Object.entries(data?.owners ?? {}).map(([id,name]) => <option key={id} value={id}>{names.get(Number(id)) ?? name}</option>)}</select></label>
      <label>Date type<select value={dateBy} onChange={e => {setDateBy(e.target.value === 'booking' ? 'booking' : 'due');if (scope === 'agenda') setScope('');}}>
        <option value="due">Deadlines</option><option value="booking">Booked visits</option>
      </select></label>
      <label>From<input type="date" value={from} onChange={e => {setFrom(e.target.value);setMonth('');if (scope === 'agenda') setScope('');}}/></label>
      <label>To<input type="date" value={to} onChange={e => {setTo(e.target.value);if (scope === 'agenda') setScope('');}}/></label>
    </div>
    <div className="work-toolbar">
      <div className="work-buttons work-view-controls">
        <button className="secondary" aria-pressed={!calendar} onClick={() => setCalendar(false)}>Agenda</button>
        <button className="secondary" aria-pressed={calendar} onClick={() => setCalendar(true)}>Calendar</button>
        {data && <a href={apiUrl('exports/work', exportQuery.toString())}>Download Excel</a>}
      </div>
      {data && calendar && first && <nav className="work-month-controls" aria-label="Calendar month navigation">
        <button className="secondary" onClick={() => setMonth(monthShift(month,-1))}>Previous month</button>
        <h3 aria-live="polite">{new Intl.DateTimeFormat('en-GB',{month:'long',year:'numeric',timeZone:'UTC'}).format(first)}</h3>
        <button className="secondary" onClick={() => setMonth(monthShift(month,1))}>Next month</button>
      </nav>}
    </div>
    {work.isPending && <p role="status">Loading work…</p>}
    {work.error && <p className="error" role="alert">{work.error.message}</p>}
    {data && (calendar && first ?
      <div className="work-calendar">
        {['Mon','Tue','Wed','Thu','Fri','Sat','Sun'].map(day => <strong key={day}>{day}</strong>)}
        {Array.from({length:blankDays}, (_,index) => <span key={'blank-'+index} />)}
        {Array.from({length:days}, (_,index) => {
          const date = month + '-' + String(index + 1).padStart(2,'0');
          return <div className="work-day" key={date}><time dateTime={date}>{index+1}</time>
            {entries.filter(entry => entry.date === date).map(({item,label,key}) => <button className="work-link" key={item.kind+'-'+item.id+'-'+key} onClick={() => key === 'due' ? open(item) : openAsset(item.asset_id,key)}>{label} · {title(item)} · {item.title}</button>)}
          </div>;
        })}
      </div>
    : dateBy === 'booking' ? (entries.length ? <ul className="work-items">{entries.map(({date,item,key})=><li key={key}>
      <button className="work-link" onClick={()=>openAsset(item.asset_id,key)}>{title(item)} · {item.title}</button>
      <small>Booked {dateLabel(date)} · {item.due ? 'Due '+dateLabel(item.due) : 'No deadline set'}</small>
    </li>)}</ul> : <p>No matching booked visits.</p>) : scopedAgenda ? <>
      {overdue.length > 0 && <section><h3>Overdue</h3>{renderItems(overdue)}</section>}
      {[...groups].sort(([a],[b]) => a.localeCompare(b)).map(([week, items]) => <section key={week}><h3>Week of {dateLabel(week)}</h3>{renderItems(items)}</section>)}
      {overdue.length === 0 && groups.size === 0 && <p>No matching work in the next 30 days.</p>}
    </> : renderItems(data.items))}
  </section>;
}
