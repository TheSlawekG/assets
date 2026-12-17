import { useQuery } from '@tanstack/react-query';
import { api } from './api';
import { dateLabel, workUrl } from './UpcomingWork';
import { assetGroupParams, withAssetGroup, type AssetGroupProps } from './AssetGroupFilter';
import './overview.css';

type Count = number | string | null;
type Summary = {
  id: number; kind: 'inspection' | 'action'; asset_id: string; asset: string; plant_number: string | null;
  title: string; due: string | null; owner: string | null; owner_id: number | null; provider_name: string | null;
};
const series = [
  { key: 'inspection', label: 'Inspection deadlines' },
  { key: 'action', label: 'Action deadlines' },
  { key: 'booking', label: 'Booked visits' },
] as const;
type Week = { from: string; to: string } & Record<typeof series[number]['key'], number>;
type OverviewData = {
  counts: Record<'active_assets' | 'overdue' | 'due_30' | 'open_findings' | 'overdue_actions', Count>;
  weeks: Week[]; today: string; overdue: Summary[];
  visits: (Summary & { booking_id: number; booked_for: string })[];
  attention: Record<'due_unbooked' | 'unassigned' | 'awaiting_review', number>;
  imports: number | null;
};

const assetName = (item: Summary) => [item.plant_number, item.asset].filter(Boolean).join(' · ');
const number = (value: Count | undefined) => value == null ? '—' : Number(value).toLocaleString('en-GB');

export function Overview({ openAsset, group, groupFilter }: AssetGroupProps & { openAsset: (id: string, record: string) => void }) {
  const groupQuery = new URLSearchParams(assetGroupParams(group)).toString();
  const overview = useQuery({queryKey:['overview',groupQuery],queryFn:()=>api<OverviewData>('overview?' + groupQuery)});
  const filteredWorkUrl = (parameters: Record<string,string>) => workUrl({calendar:'0',...parameters,...assetGroupParams(group)});
  const data = overview.data;
  const metricLinks = [
    { label:'Active assets', note:'Assets in the live register.', value:data?.counts.active_assets, href:withAssetGroup('/?view=assets',group), tone:'' },
    { label:'Overdue inspections', note:'Inspection deadlines before today.', value:data?.counts.overdue, href:filteredWorkUrl({kind:'inspection',scope:'overdue'}), tone:'danger-card' },
    { label:'Inspections due within 30 days', note:'Inspection deadlines from today through 30 days ahead.', value:data?.counts.due_30, href:filteredWorkUrl({kind:'inspection',scope:'due_30'}), tone:'warning-card' },
    { label:'Open actions', note:'All open corrective actions, including overdue actions.', value:data?.counts.open_findings, href:filteredWorkUrl({kind:'action',scope:''}), tone:'warning-card' },
    { label:'Overdue actions', note:'Open corrective actions with deadlines before today.', value:data?.counts.overdue_actions, href:filteredWorkUrl({kind:'action',scope:'overdue'}), tone:'danger-card' },
  ];
  const peak = Math.max(1, ...(data?.weeks.flatMap(week => series.map(({key}) => week[key])) ?? []));
  return <>
    <div className="overview-toolbar"><h2 className="overview-title">Overview</h2>{groupFilter}</div>
    <section className="metrics" aria-label="Compliance summary">
      {metricLinks.map(metric=><article className={metric.tone} key={metric.label}>
        <a className="overview-metric" href={metric.href}><span className="metric-label">{metric.label}<span className="metric-info" title={metric.note} aria-label={metric.note}>i</span></span><strong>{number(metric.value)}</strong></a>
      </article>)}
    </section>
    {overview.isPending && <p role="status">Loading overview…</p>}
    {overview.error && <p className="error" role="alert">{overview.error.message}</p>}
    {data && <div className="overview-panels">
      <section className="register-card overview-panel" aria-labelledby="forecast-heading">
        <div className="overview-heading"><h3 id="forecast-heading">Next 30 days</h3><a href={filteredWorkUrl({calendar:'1'})}>Open calendar</a></div>
        <div className="forecast" aria-label="Work by week and type">
          {data.weeks.map(week => <section className="forecast-week" key={week.from}>
            <h4>{dateLabel(week.from)} – {dateLabel(week.to)}</h4>
            {series.map(({key,label}) => {
              const parameters = {scope:'',from:week.from,to:week.to,kind:key === 'booking' ? 'inspection' : key,date_by:key === 'booking' ? 'booking' : 'due'};
              return <a className={'forecast-row forecast-'+key} key={key} href={filteredWorkUrl(parameters)}
                aria-label={label+', '+number(week[key])+', '+dateLabel(week.from)+' to '+dateLabel(week.to)}>
                <span>{label}</span><meter aria-hidden="true" min={0} max={peak} value={week[key]}/><strong>{number(week[key])}</strong>
              </a>;
            })}
          </section>)}
        </div>
        {data.weeks.every(week => series.every(({key})=>week[key] === 0)) && <p>No deadlines or visits scheduled in this period.</p>}
      </section>
      <section className="register-card overview-panel" aria-labelledby="attention-heading">
        <h3 id="attention-heading">Needs attention</h3>
        <ul className="overview-shortcuts">
          <li><a href={filteredWorkUrl({scope:'due_unbooked',kind:'inspection'})}>Due within 30 days without a booking <strong>{number(data.attention.due_unbooked)}</strong></a></li>
          <li><a href={filteredWorkUrl({scope:'unassigned'})}>Unassigned work <strong>{number(data.attention.unassigned)}</strong></a></li>
          <li><a href={filteredWorkUrl({scope:'awaiting_review',kind:'action'})}>Actions awaiting review <strong>{number(data.attention.awaiting_review)}</strong></a></li>
          {data.imports !== null && <li><a href="/?view=import-review">Unresolved imported findings across the register <strong>{number(data.imports)}</strong></a></li>}
        </ul>
        <div className="overview-heading"><h4>Oldest overdue</h4><a href={filteredWorkUrl({scope:'overdue'})}>View overdue work</a></div>
        {data.overdue.length ? <ul className="work-items">{data.overdue.map(item => <li key={item.kind+'-'+item.id}>
          <button className="work-link" onClick={()=>openAsset(item.asset_id,item.kind+'-'+item.id)}>{assetName(item)} · {item.title}</button>
          <small>{item.kind === 'inspection' ? 'Inspection' : 'Action'} · Due {dateLabel(item.due!)} · {item.owner_id ? item.owner || 'Employee '+item.owner_id : 'Unassigned'}</small>
        </li>)}</ul> : <p>No overdue work.</p>}
      </section>
      <section className="register-card overview-panel" aria-labelledby="visits-heading">
        <div className="overview-heading"><h3 id="visits-heading">Next booked visits</h3><a href={filteredWorkUrl({calendar:'1',scope:'',date_by:'booking',kind:'inspection',from:data.today})}>Open visits calendar</a></div>
        {data.visits.length ? <ul className="work-items">{data.visits.map(item => <li key={item.booking_id}>
          <button className="work-link" onClick={()=>openAsset(item.asset_id,'booking-'+item.booking_id)}>{assetName(item)} · {item.title}</button>
          <small>Booked {dateLabel(item.booked_for)}{item.provider_name && ' · '+item.provider_name} · {item.due ? 'Due '+dateLabel(item.due) : 'No deadline set'}</small>
        </li>)}</ul> : <div><p>No upcoming visits booked.</p><a href={filteredWorkUrl({scope:'due_unbooked',kind:'inspection'})}>View inspections due without a booking</a></div>}
      </section>
    </div>}
  </>;
}
