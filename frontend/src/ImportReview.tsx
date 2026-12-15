import { useState, type FormEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from './api';

type Finding = { id: number; source_sheet: string; source_row_number: number; source_identifier: string | null; source_filename: string; details: string; finding_text: string | null };
type Candidate = { id: string; plant_number: string | null; old_plant_number: string | null; serial_number: string | null; description: string; location_name: string | null; lifecycle_status: string };

export function ImportReview() {
  const [selection, select] = useState<number | null>(null);
  const reviews = useQuery({queryKey:['import-review'],queryFn:()=>api<{items:Finding[]}>('import-review')});
  return <section className="register-card work-panel">
    <div className="detail-head"><h2>Review imported findings</h2><a href="/?view=assets">Asset List</a></div>
    {reviews.isPending && <p role="status">Loading findings…</p>}
    {reviews.error && <p className="error">{reviews.error.message}</p>}
    {reviews.data?.items.length === 0 && <p>All imported findings have been reviewed.</p>}
    <ul className="work-items">{reviews.data?.items.map(item => <li key={item.id}>
      <button className="work-link" aria-expanded={selection === item.id} onClick={()=>select(selection===item.id ? null : item.id)}>
        {item.finding_text || item.source_identifier || 'Finding'}
      </button>
      <small>{item.source_filename} · {item.source_sheet} · Row {item.source_row_number}</small>
      {selection === item.id && <ResolveFinding item={item} close={()=>select(null)}/>}
    </li>)}</ul>
  </section>;
}

function ResolveFinding({ item, close }: { item: Finding; close: () => void }) {
  const client = useQueryClient();
  const [search, setSearch] = useState('');
  const [query, setQuery] = useState('');
  const [selected, select] = useState('');
  const [reason, setReason] = useState('');
  const source = JSON.parse(item.details) as { machine_no?: string; serial_number?: string };
  const candidates = useQuery({queryKey:['import-candidates',item.id,query],queryFn:()=>api<{items:Candidate[]}>('import-review/'+item.id+'?'+new URLSearchParams({q:query}))});
  const resolve = useMutation({
    mutationFn:()=>api('import-review/'+item.id,{method:'POST',body:JSON.stringify({asset_id:selected,reason})}),
    onSuccess:async()=>{
      await Promise.all(['import-review','import-status','work','assets','dashboard'].map(key=>client.invalidateQueries({queryKey:[key]})));
      close();
    },
  });
  const find = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    select('');
    setQuery(search.trim());
  };
  return <div className="work-form">
    <p>Source plant number {source.machine_no || '—'} · Serial {source.serial_number || '—'}</p>
    <form onSubmit={find}><label>Find another asset<input value={search} onChange={e=>setSearch(e.target.value)} maxLength={200}/></label><button className="secondary">Search assets</button></form>
    {candidates.isPending && <p role="status">Looking up assets…</p>}
    {candidates.error && <p className="error">{candidates.error.message}</p>}
    <form onSubmit={e=>{e.preventDefault(); if (selected && reason.trim()) resolve.mutate();}}>
      <label>Confirm asset<select required value={selected} onChange={e=>select(e.target.value)}>
        <option value="">{candidates.data?.items.length === 0 ? 'No matching assets' : 'Select an asset'}</option>
        {candidates.data?.items.map(candidate=><option value={candidate.id} key={candidate.id}>
          {[candidate.plant_number || candidate.old_plant_number,candidate.serial_number,candidate.description,candidate.location_name,candidate.lifecycle_status].filter(Boolean).join(' · ')}
        </option>)}
      </select></label>
      <label>Reason for matching<textarea required maxLength={1000} value={reason} onChange={e=>setReason(e.target.value)}/></label>
      {resolve.error && <p className="error">{resolve.error.message}</p>}
      <button disabled={!selected || !reason.trim() || resolve.isPending}>{resolve.isPending ? 'Linking…' : 'Confirm and link finding'}</button>
    </form>
  </div>;
}
