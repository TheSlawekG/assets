import { Fragment, useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api } from './api';
import { apiUrl, dateLabel } from './UpcomingWork';

type Requirement = {
  id: number; inspection_type: string; interval_months: number | null;
  provider_name: string | null; last_completed_on: string | null; next_due_on: string | null; status_override: string;
};
type Inspection = {
  id: number; inspection_requirement_id: number; inspection_type: string;
  completed_on: string; outcome: string; report_reference: string | null; notes: string | null; completed_by: string | null;
};
type Booking = { id: number; inspection_requirement_id: number; booked_for: string; booking_status: string; service_type: string; notes: string | null };
type Finding = {
  id: number; inspection_event_id: number | null; finding_text: string;
  action_owner_employee_id: number | null; action_owner_name: string | null; target_completion_on: string | null;
  actual_completion_on: string | null; action_progress: string | null; review_requested_at: string | null;
  status: string; hse_priority: string | null; engineer_notes: string | null; she_notes: string | null;
};
type Evidence = { id: string; original_filename: string; inspection_event_id: number | null; finding_id: number | null };
type Asset = {
  description: string; plant_number: string | null; old_plant_number: string | null; serial_number: string | null;
  asset_group: string | null; location_name: string | null; sub_location: string | null; grid_position: string | null;
  manufacturer: string | null; lifecycle_status: string; in_service: number; owner_name: string | null;
  responsible_employee_id: number | null; responsible_person_name: string | null;
  requirements: Requirement[]; events: Inspection[]; findings: Finding[]; bookings: Booking[]; documents: Evidence[];
};
type Employee = { employee_id: number; display_name: string };
type Fields = Record<string, string>;
const date = (value: string | null) => value ? dateLabel(value) : 'Not recorded';

function WorkForm({ label, submit, children, showInspectionLink = false }: {
  label: string;
  submit: (data: Fields, file?: File) => Promise<unknown>;
  children?: ReactNode;
  showInspectionLink?: boolean;
}) {
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState('');
  const [savedInspection, setSavedInspection] = useState<number>();
  const [formVersion, setFormVersion] = useState(0);
  const locked = useRef(false);
  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (locked.current) return;
    const form = event.currentTarget;
    const formData = new FormData(form);
    const attachment = formData.get('file');
    formData.delete('file');
    const fields = Object.fromEntries(formData) as Fields;
    locked.current = true;
    setBusy(true);
    setMessage('');
    setSavedInspection(undefined);
    try {
      const result = await submit(fields, attachment instanceof File && attachment.name ? attachment : undefined) as {id?: number; needs_review?: boolean} | undefined;
      setMessage(result?.needs_review ? 'Saved. This inspection needs follow-up.' : 'Saved.');
      if (showInspectionLink) setSavedInspection(result?.id);
      if (label === 'Record inspection' || label.startsWith('Add ')) setFormVersion(version => version + 1);
    } catch (error) {
      setMessage(error instanceof Error ? error.message : 'Unable to save.');
    } finally {
      locked.current = false;
      setBusy(false);
    }
  }
  return <details><summary>{label}</summary><form onSubmit={save}><Fragment key={formVersion}>{children}</Fragment>
    <div className="actions"><button disabled={busy}>{busy ? 'Saving…' : label}</button></div>
    {message && <p role="status">{message}{savedInspection !== undefined && <> <a href={'#inspection-event-'+savedInspection}>View saved inspection</a></>}</p>}
  </form></details>;
}

function Field({ name, label, initial = '', type = 'text', required = false }: {
  name: string; label: string; initial?: string | number | null; type?: string; required?: boolean;
}) {
  return <label>{label}<input name={name} type={type} defaultValue={initial ?? ''} required={required}/></label>;
}

function Owner({ employees, current, name }: { employees: Employee[] | undefined; current?: number | null; name: string }) {
  return <label>Responsible employee
    <select name={name} defaultValue={current ?? ''} disabled={!employees}>
      <option value="">Unassigned</option>
      {current && !employees?.some(employee => employee.employee_id === current) && <option value={current}>Employee {current}</option>}
      {employees?.map(employee => <option value={employee.employee_id} key={employee.employee_id}>{employee.display_name}</option>)}
    </select>
    {!employees && <small>Employee directory unavailable or loading.</small>}
  </label>;
}

function RequirementFields({ row }: { row?: Requirement }) {
  return <>
    <Field name="inspection_type" label="Inspection type" initial={row?.inspection_type} required/>
    <Field name="interval_months" label="Interval in months" initial={row?.interval_months} type="number"/>
    <Field name="provider_name" label="Provider" initial={row?.provider_name}/>
    <Field name="next_due_on" label="Next due" initial={row?.next_due_on} type="date"/>
    <label>Inspection status<select name="status_override" defaultValue={row?.status_override ?? 'normal'}>
      <option value="normal">Normal</option><option value="out_of_service">Out of service</option>
    </select></label>
    {row && <Field name="override_reason" label="Reason for changing the due date"/>}
  </>;
}

function CompletionFields({ row, manager }: { row: Requirement; manager: boolean }) {
  const [completed, setCompleted] = useState('');
  const [outcome, setOutcome] = useState('Pass');
  const [override, setOverride] = useState('');
  const [filename, setFilename] = useState('');
  const attachment = useRef<HTMLInputElement>(null);
  const historical = !!row.last_completed_on && completed < row.last_completed_on;
  let proposed = row.next_due_on;
  if (completed && outcome !== 'Fail' && row.interval_months && !historical) {
    const end = new Date(completed + 'T12:00:00Z');
    const day = end.getUTCDate();
    end.setUTCDate(1);
    end.setUTCMonth(end.getUTCMonth() + Number(row.interval_months));
    const max = new Date(Date.UTC(end.getUTCFullYear(), end.getUTCMonth() + 1, 0)).getUTCDate();
    end.setUTCDate(Math.min(day, max));
    proposed = override || end.toISOString().slice(0,10);
  }
  return <>
    <label>Completed on<input type="date" name="completed_on" required value={completed} onChange={e => setCompleted(e.target.value)}/></label>
    <label>Outcome<select name="outcome" value={outcome} onChange={e => setOutcome(e.target.value)}><option>Pass</option><option>Fail</option><option>Completed</option></select></label>
    <Field name="report_reference" label="Report reference"/>
    <label>Inspection notes<textarea name="notes" maxLength={10000}/></label>
    <div className="work-buttons inspection-attachment">
      <input ref={attachment} name="file" type="file" hidden accept="application/pdf,image/jpeg,image/png"
        onChange={e=>setFilename(e.currentTarget.files?.[0]?.name ?? '')}/>
      <button type="button" className="secondary" onClick={()=>attachment.current?.click()}>
        {filename ? 'Replace inspection document' : 'Attach inspection document'}
      </button>
      <span className="inspection-filename" aria-live="polite">{filename || 'Optional · PDF, JPEG or PNG'}</span>
      {filename && <button type="button" className="secondary" onClick={()=>{
        if (attachment.current) attachment.current.value = '';
        setFilename('');
      }}>Remove document</button>}
    </div>
    {manager && !!row.interval_months && completed && !historical && outcome !== 'Fail' && <>
      <label>Override next due date<input type="date" name="next_due_on" value={override} onChange={e => setOverride(e.target.value)}/></label>
      <Field name="override_reason" label="Override reason" required={!!override}/>
    </>}
    <p>Next due after saving: {date(proposed)}</p>
    {(!row.interval_months || outcome === 'Fail') && <p>{outcome === 'Fail' ? 'Record any corrective action after saving.' : 'Set an inspection interval to calculate future due dates.'}</p>}
  </>;
}

function BookingFields({ row, requirement }: { row?: Booking; requirement: Requirement }) {
  return <>
    <Field name="booked_for" label="Booked for" initial={row?.booked_for} type="date" required/>
    <Field name="service_type" label="Service type" initial={row?.service_type ?? requirement.inspection_type} required/>
    <label>Booking status<select name="booking_status" defaultValue={row?.booking_status.toLowerCase() ?? 'booked'}>
      <option value="booked">Booked</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option>
      {row && !['booked','completed','cancelled'].includes(row.booking_status.toLowerCase()) && <option value={row.booking_status.toLowerCase()}>{row.booking_status}</option>}
    </select></label>
    <label>Booking notes<textarea name="notes" defaultValue={row?.notes ?? ''}/></label>
  </>;
}

export function AssetWorkflow({ id, record, role, close }: { id: string; record?: string; role: string; close: () => void }) {
  const canEdit = role === 'asset_editor' || role === 'compliance_manager';
  const manager = role === 'compliance_manager';
  const client = useQueryClient();
  const [uploadMessage, setUploadMessage] = useState('');
  const [serviceChange, setServiceChange] = useState<boolean | null>(null);
  const [serviceReason, setServiceReason] = useState('');
  const asset = useQuery({queryKey:['asset',id],queryFn:()=>api<Asset>('assets/'+id)});
  const audit = useQuery({
    queryKey:['asset-audit',id], enabled:manager,
    queryFn:()=>api<{items:{id:number;actor_id:string;action:string;created_at:string;details:unknown}[]}>('assets/'+id+'/audit'),
  });
  const employees = useQuery({
    queryKey:['employees'], enabled:manager,
    queryFn:async()=>(await api<{employees:Employee[]}>('employees')).employees,
  });
  const dialog = useRef<HTMLElement>(null);
  useEffect(() => {
    if (!asset.isSuccess || !record) return;
    const item = dialog.current?.querySelector<HTMLElement>('[id="'+CSS.escape(record)+'"]');
    item?.scrollIntoView({block:'nearest'});
    item?.focus({preventScroll:true});
  }, [asset.isSuccess, record]);
  const refresh = async () => {
    await Promise.all(['asset','asset-audit','assets','work','overview','dashboard','shopfloor-map-assets','shopfloor-assets'].map(key => client.invalidateQueries({queryKey:[key]})));
  };
  const save = async (path: string, data: object, method = 'POST') => {
    const result = await api(path, {method,body:JSON.stringify(data)});
    await refresh();
    return result;
  };
  const changeService = useMutation({
    mutationFn: (inService: boolean) => save('assets/'+id+'/service-status',{in_service:inService,reason:serviceReason}),
    onSuccess: () => setServiceChange(null),
  });
  const recordInspection = async (requirement: number, fields: Fields, file?: File) => {
    const path = 'requirements/'+requirement+'/events';
    if (!file) return save(path,fields);
    const body = new FormData();
    Object.entries(fields).forEach(([key,value])=>body.set(key,value));
    body.set('file',file);
    const result = await api(path,{method:'POST',body});
    await refresh();
    return result;
  };
  const attachments = (event?: number, finding?: number) => {
    const items = asset.data?.documents.filter(doc => finding
      ? doc.finding_id === finding
      : doc.finding_id === null && doc.inspection_event_id === (event ?? null)) ?? [];
    return <>
      {items.length > 0 && <ul>{items.map(doc => <li key={doc.id}><a href={apiUrl('documents/'+doc.id+'/download')}>{doc.original_filename}</a></li>)}</ul>}
      {canEdit && <label className="upload">{event ? 'Upload inspection document' : 'Upload evidence'}<input type="file" aria-label={event ? 'Upload inspection document' : 'Upload PDF, JPEG or PNG evidence'} accept="application/pdf,image/jpeg,image/png" onChange={async e => {
        const input = e.currentTarget;
        const file = input.files?.[0];
        if (!file) return;
        input.disabled = true;
        setUploadMessage('Uploading evidence…');
        const body = new FormData();
        body.set('file', file);
        if (event) body.set('inspection_event_id', String(event));
        if (finding) body.set('finding_id', String(finding));
        try {
          const response = await fetch(apiUrl('assets/'+id+'/documents'), {
            method:'POST', body, headers:{'X-CSRF-Token':document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''},
          });
          if (!response.ok) throw new Error((await response.json()).error ?? 'Upload failed.');
          await refresh();
          setUploadMessage('Evidence uploaded.');
        } catch (error) {
          setUploadMessage(error instanceof Error ? error.message : 'Upload failed.');
        } finally {
          input.value = '';
          input.disabled = false;
        }
      }}/></label>}
    </>;
  };
  const a = asset.data;
  const registered = a?.lifecycle_status === 'active';
  const inService = Boolean(a?.in_service);
  const serviceLabel = registered ? (inService ? 'Active' : 'Inactive') : 'Decommissioned';
  const person = a && (employees.data?.find(e=>e.employee_id === a.responsible_employee_id)?.display_name
    ?? a.responsible_person_name ?? (a.responsible_employee_id ? 'Employee '+a.responsible_employee_id : 'Unassigned'));
  return <div className="modal" role="dialog" aria-modal="true" aria-label="Asset details" onKeyDown={event => {
    if (event.key === 'Escape') close();
  }}><section className="detail" ref={dialog}>
    <div className="detail-head"><div><h2>{a ? [a.plant_number || a.old_plant_number,a.description].filter(Boolean).join(' · ') : 'Asset details'}</h2>
      {a?.asset_group && <p>{a.asset_group}</p>}</div>
      <div className="work-buttons">
        {a && <button className="secondary" onClick={() => window.print()}>Print history</button>}
        {a && (manager && registered ? <button className="secondary" aria-expanded={serviceChange !== null}
          onClick={()=>{
            changeService.reset();
            setServiceReason('');
            setServiceChange(serviceChange === null ? !inService : null);
          }} disabled={changeService.isPending}>Service status: {serviceLabel}</button>
          : <span className={'pill'+(registered && inService ? ' ok' : '')}>{serviceLabel}</span>)}
        <button className="secondary" onClick={close}>Close</button>
      </div>
    </div>
    {asset.isPending && <p role="status">Loading asset…</p>}
    {asset.error && <p className="error">{asset.error.message}</p>}
    {a && <div className="work-history work-form">
      {serviceChange !== null && <form onSubmit={event=>{
        event.preventDefault();
        if (!changeService.isPending && serviceReason.trim()) changeService.mutate(serviceChange);
      }}>
        <h3>Mark asset {serviceChange ? 'Active' : 'Inactive'}</h3>
        <label>Reason<textarea required value={serviceReason} maxLength={1000} onChange={e=>setServiceReason(e.target.value)}/></label>
        {changeService.error && <p className="error" role="alert">{changeService.error.message}</p>}
        <div className="actions">
          <button className="secondary" type="button" disabled={changeService.isPending} onClick={()=>setServiceChange(null)}>Cancel status change</button>
          <button disabled={!serviceReason.trim() || changeService.isPending}>Confirm status change</button>
        </div>
      </form>}
      <dl><dt>Serial number</dt><dd>{a.serial_number ?? '—'}</dd><dt>Location</dt><dd>{[a.location_name,a.sub_location,a.grid_position].filter(Boolean).join(' · ') || '—'}</dd>
        <dt>Manufacturer</dt><dd>{a.manufacturer ?? '—'}</dd><dt>Lifecycle</dt><dd>{a.lifecycle_status}</dd>
        <dt>Service status</dt><dd>{serviceLabel}</dd>
        <dt>Owner</dt><dd>{a.owner_name || 'Not recorded'}</dd>
        <dt>Responsible person</dt><dd>{person}{!a.responsible_employee_id && a.responsible_person_name && ' (Not linked)'}</dd></dl>
      {manager && <WorkForm label="Change responsible person" submit={data => save('assets/'+id+'/responsibility',data)}>
        <Owner employees={employees.data} current={a.responsible_employee_id} name="employee_id"/>
      </WorkForm>}
      <h3>Inspection requirements and bookings</h3>
      {a.requirements.length === 0 && <p>No inspection requirements.</p>}
      {manager && <WorkForm label="Add requirement" submit={data => save('assets/'+id+'/requirements',data)}><RequirementFields/></WorkForm>}
      {a.requirements.map(row => <section className="work-record" id={'inspection-'+row.id} tabIndex={-1} key={row.id}>
        <h4>{row.inspection_type}</h4><p>Last completed {date(row.last_completed_on)} · Next due {date(row.next_due_on)} · {row.provider_name || 'Provider not recorded'}</p>
        <small>{row.status_override === 'out_of_service' ? 'Out of service' : row.interval_months ? 'Every '+row.interval_months+' months' : 'Interval needs review'}</small>
        {manager && <WorkForm label="Edit requirement" submit={data => save('requirements/'+row.id,data,'PATCH')}><RequirementFields row={row}/></WorkForm>}
        {canEdit && <WorkForm label="Record inspection" showInspectionLink submit={(fields,file) => recordInspection(row.id,fields,file)}><CompletionFields row={row} manager={manager}/></WorkForm>}
        {manager && <WorkForm label="Add booking" submit={data => save('requirements/'+row.id+'/bookings',data)}><BookingFields requirement={row}/></WorkForm>}
        {a.bookings.filter(b=>b.inspection_requirement_id === row.id).map(b=><div key={b.id} id={'booking-'+b.id} tabIndex={-1} className="work-record">
          <p>Booked {date(b.booked_for)} · {b.service_type} · {b.booking_status}</p>{b.notes && <small>{b.notes}</small>}
          {manager && <WorkForm label="Edit booking" submit={data=>save('bookings/'+b.id,data,'PATCH')}><BookingFields row={b} requirement={row}/></WorkForm>}
        </div>)}
      </section>)}
      <h3>Inspection history</h3>
      {a.events.length === 0 && <p>No inspection events recorded in Assets.</p>}
      {a.events.map(row => <section className="work-record" id={'inspection-event-'+row.id} tabIndex={-1} key={row.id}>
        <strong>{row.inspection_type} · {date(row.completed_on)} · {row.outcome}</strong>
        {row.report_reference && <small>Report {row.report_reference}</small>}
        {row.notes && <p>{row.notes}</p>}
        {a.findings.filter(finding => finding.inspection_event_id === row.id).map(finding =>
          <a key={finding.id} href={'#action-'+finding.id}>Follow-up: {finding.finding_text}</a>)}
        {attachments(row.id)}
      </section>)}
      <h3>Corrective actions</h3>
      {canEdit && <WorkForm label="Add action" submit={data=>save('assets/'+id+'/findings',{...data,finding_type:'Corrective action'})}>
        <label>Action description<textarea name="finding_text" required maxLength={10000}/></label>
        <Field name="target_completion_on" label="Target date" type="date"/>
        {manager && <Owner employees={employees.data} name="action_owner_employee_id"/>}
        {a.events.length > 0 && <label>Related inspection<select name="inspection_event_id"><option value="">None</option>{a.events.map(e=><option key={e.id} value={e.id}>{e.inspection_type} · {date(e.completed_on)}</option>)}</select></label>}
      </WorkForm>}
      {a.findings.map(row => <section className="work-record" id={'action-'+row.id} tabIndex={-1} key={row.id}>
        <strong>{row.finding_text}</strong><small>{row.review_requested_at ? 'Awaiting review' : row.status} · {row.action_owner_name || 'Unassigned'} · Target {date(row.target_completion_on)}</small>
        {row.actual_completion_on && <small>Closed {date(row.actual_completion_on)}</small>}
        {row.action_progress && <p>{row.action_progress}</p>}
        {row.engineer_notes && <p>{row.engineer_notes}</p>}
        {canEdit && row.status === 'open' && <>
          <WorkForm label="Update progress" submit={data=>save('findings/'+row.id+'/progress',data)}>
            <Field name="action_progress" label="Progress" initial={row.action_progress}/><label>Notes<textarea name="engineer_notes" defaultValue={row.engineer_notes ?? ''}/></label>
          </WorkForm>
          {manager && <WorkForm label="Assign or reschedule" submit={data=>save('findings/'+row.id+'/planning',data)}>
            <Owner employees={employees.data} current={row.action_owner_employee_id} name="action_owner_employee_id"/>
            <Field type="date" name="target_completion_on" label="Target date" initial={row.target_completion_on}/>
            <Field name="hse_priority" label="Priority" initial={row.hse_priority}/>
          </WorkForm>}
          {!row.review_requested_at && <WorkForm label="Submit for review" submit={()=>save('findings/'+row.id+'/review',{decision:'submit'})}/>}
          {manager && row.review_requested_at && <WorkForm label="Return for updates" submit={data=>save('findings/'+row.id+'/review',{...data,decision:'return'})}><Field name="reason" label="Reason" required/></WorkForm>}
          {manager && <WorkForm label="Close action" submit={data=>save('findings/'+row.id+'/review',{...data,decision:'close'})}><Field name="reason" label="Closure notes"/></WorkForm>}
        </>}
        {attachments(undefined,row.id)}
      </section>)}
      <h3>Asset evidence</h3>
      {attachments()}
      {uploadMessage && <p role="status">{uploadMessage}</p>}
      {manager && <><h3>Activity</h3>{audit.error && <p className="error">{audit.error.message}</p>}
        {audit.data?.items.map(entry=><div key={entry.id}><strong>{entry.action.replaceAll('_',' ')}</strong> · {entry.actor_id} · {entry.created_at}
          {entry.details != null && <details><summary>Change details</summary><pre>{JSON.stringify(entry.details,null,2)}</pre></details>}</div>)}</>}
    </div>}
  </section></div>;
}
