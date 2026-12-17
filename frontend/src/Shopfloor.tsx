import { useMemo, useRef, useState, type MouseEvent, type PointerEvent, type WheelEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { z } from 'zod';
import { api } from './api';
import { assetGroupParams, type AssetGroupProps } from './AssetGroupFilter';
import './shopfloor.css';
import './shopfloor-status.css';

const assetSchema = z.object({
  id: z.string(), plant_number: z.string().nullable(), old_plant_number: z.string().nullable(),
  serial_number: z.string().nullable(), description: z.string(), asset_group: z.string().nullable(),
  location_name: z.string().nullable(), sub_location: z.string().nullable(), grid_position: z.string().nullable(),
  next_due_on: z.string().nullable(), x_percent: z.union([z.number(), z.string()]).nullable(),
  y_percent: z.union([z.number(), z.string()]).nullable(),
  map_compliance_status: z.enum(['critical', 'warning', 'unknown', 'ok']),
});
const mapSchema = z.object({ items: z.array(assetSchema) });
const MIN_ZOOM = 1, MAX_ZOOM = 2, ZOOM_STEP = .25;
type MapAsset = z.infer<typeof assetSchema>;
type Point = { x: number; y: number };
type Pan = Point;
const assetName = (asset: MapAsset) => asset.plant_number || asset.old_plant_number || asset.description;
const hasPosition = (asset: MapAsset) => asset.x_percent !== null && asset.y_percent !== null;
const distance = (a: Point, b: Point) => Math.hypot(a.x - b.x, a.y - b.y);
const complianceStatusLabel = (status: MapAsset['map_compliance_status']) => ({
  critical: 'Action required', warning: 'Attention needed', unknown: 'No inspection date', ok: 'No action needed',
}[status]);

export function Shopfloor({ canEdit, group, groupFilter }: AssetGroupProps & { canEdit: boolean }) {
  const [query, setQuery] = useState('');
  const [mapStatus, setMapStatus] = useState<'all' | 'mapped' | 'unmapped'>('all');
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [moving, setMoving] = useState(false);
  const [hoveredId, setHoveredId] = useState<string | null>(null);
  const [pinnedTooltipId, setPinnedTooltipId] = useState<string | null>(null);
  const [zoom, setZoom] = useState(MIN_ZOOM);
  const [pan, setPan] = useState<Pan>({ x: 0, y: 0 });
  const canvas = useRef<HTMLDivElement>(null);
  const stage = useRef<HTMLDivElement>(null);
  const panRef = useRef<Pan>({ x: 0, y: 0 });
  const pointers = useRef(new Map<number, Point>());
  const dragStart = useRef<{ pointer: Point; pan: Pan } | null>(null);
  const pinchStart = useRef<{ distance: number; zoom: number } | null>(null);
  const suppressClick = useRef(false);
  const client = useQueryClient();

  const clampPan = (candidate: Pan, sizeMultiplier = 1): Pan => {
    if (!canvas.current || !stage.current) return candidate;
    const x = Math.max(0, (canvas.current.offsetWidth * sizeMultiplier - stage.current.clientWidth) / 2);
    const y = Math.max(0, (canvas.current.offsetHeight * sizeMultiplier - stage.current.clientHeight) / 2);
    return { x: Math.max(-x, Math.min(x, candidate.x)), y: Math.max(-y, Math.min(y, candidate.y)) };
  };
  const setMapPan = (candidate: Pan, sizeMultiplier = 1) => {
    const next = clampPan(candidate, sizeMultiplier);
    panRef.current = next;
    setPan(next);
  };
  const setMapZoom = (candidate: number) => {
    const next = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, Math.round(candidate * 100) / 100));
    setZoom(next);
    setMapPan(panRef.current, next / zoom);
  };
  const listFilters = new URLSearchParams({q:query,map_status:mapStatus,...assetGroupParams(group)}).toString();
  const listAssets = useQuery({
    queryKey: ['shopfloor-assets', listFilters],
    queryFn: async () => mapSchema.parse(await api('shopfloor/assets?' + listFilters)),
  });
  const mapAssets = useQuery({
    queryKey: ['shopfloor-map-assets'],
    queryFn: async () => mapSchema.parse(await api('shopfloor/assets')),
  });
  const selected = useMemo(
    () => listAssets.data?.items.find((asset) => asset.id === selectedId)
      ?? mapAssets.data?.items.find((asset) => asset.id === selectedId)
      ?? null,
    [listAssets.data, mapAssets.data, selectedId],
  );
  const save = useMutation({
    mutationFn: ({ assetId, x, y }: { assetId: string; x: number; y: number }) =>
      api('shopfloor/positions', { method: 'POST', body: JSON.stringify({ asset_id: assetId, x_percent: x, y_percent: y }) }),
    onSuccess: () => { setMoving(false); client.invalidateQueries({ queryKey: ['shopfloor-assets'] }); client.invalidateQueries({ queryKey: ['shopfloor-map-assets'] }); },
  });
  const remove = useMutation({
    mutationFn: (assetId: string) => api(`shopfloor/positions/${assetId}`, { method: 'DELETE' }),
    onSuccess: () => { setMoving(false); client.invalidateQueries({ queryKey: ['shopfloor-assets'] }); client.invalidateQueries({ queryKey: ['shopfloor-map-assets'] }); },
  });
  const placementMode = canEdit && !!selected && (!hasPosition(selected) || moving);
  const tooltip = mapAssets.data?.items.find((asset) => asset.id === (pinnedTooltipId ?? hoveredId)) ?? null;

  const place = (event: MouseEvent<HTMLDivElement>) => {
    if (suppressClick.current) { suppressClick.current = false; return; }
    setPinnedTooltipId(null);
    const isPlacing = canEdit && !!selected && (!hasPosition(selected) || moving);
    if (!isPlacing || !canvas.current) {
      setSelectedId(null);
      setMoving(false);
      return;
    }
    const bounds = canvas.current.getBoundingClientRect();
    const x = Math.max(0, Math.min(100, (event.clientX - bounds.left) / bounds.width * 100));
    const y = Math.max(0, Math.min(100, (event.clientY - bounds.top) / bounds.height * 100));
    save.mutate({ assetId: selected.id, x, y });
  };
  const wheel = (event: WheelEvent<HTMLDivElement>) => {
    if (!event.ctrlKey && !event.metaKey) return;
    event.preventDefault();
    suppressClick.current = true;
    setMapZoom(zoom + (event.deltaY < 0 ? ZOOM_STEP : -ZOOM_STEP));
  };
  const pointerDown = (event: PointerEvent<HTMLDivElement>) => {
    suppressClick.current = false;
    pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
    event.currentTarget.setPointerCapture(event.pointerId);
    if (pointers.current.size === 2) {
      const [a, b] = Array.from(pointers.current.values());
      pinchStart.current = { distance: distance(a, b), zoom };
      dragStart.current = null;
    } else if (zoom > MIN_ZOOM) {
      dragStart.current = { pointer: { x: event.clientX, y: event.clientY }, pan: panRef.current };
    }
  };
  const pointerMove = (event: PointerEvent<HTMLDivElement>) => {
    if (!pointers.current.has(event.pointerId)) return;
    pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
    if (pointers.current.size === 2 && pinchStart.current) {
      const [a, b] = Array.from(pointers.current.values());
      suppressClick.current = true;
      setMapZoom(pinchStart.current.zoom * distance(a, b) / pinchStart.current.distance);
      return;
    }
    if (!dragStart.current) return;
    const x = event.clientX - dragStart.current.pointer.x;
    const y = event.clientY - dragStart.current.pointer.y;
    if (Math.abs(x) > 2 || Math.abs(y) > 2) suppressClick.current = true;
    setMapPan({ x: dragStart.current.pan.x + x, y: dragStart.current.pan.y + y });
  };
  const pointerEnd = (event: PointerEvent<HTMLDivElement>) => {
    pointers.current.delete(event.pointerId);
    pinchStart.current = null;
    if (pointers.current.size === 1 && zoom > MIN_ZOOM) {
      dragStart.current = { pointer: Array.from(pointers.current.values())[0], pan: panRef.current };
    } else dragStart.current = null;
  };
  const canvasStyle = {
    width: `min(${zoom * 100}cqw, ${127.47 * zoom}cqh)`,
    left: `calc(50% + ${pan.x}px)`,
    top: `calc(50% + ${pan.y}px)`,
  };
  const selectAsset = (asset: MapAsset) => { setSelectedId(asset.id); setMoving(false); };
  const cancelPlacement = () => { setMoving(false); setSelectedId(null); setPinnedTooltipId(null); };

  return <section className="shopfloor" aria-label="Shopfloor asset map">
    <aside className="shopfloor-sidebar" style={{ paddingTop: '10px' }}>
      {groupFilter}
      <div className="shopfloor-filter">
        <select aria-label="Map status" value={mapStatus} onChange={(event) => setMapStatus(event.target.value as 'all' | 'mapped' | 'unmapped')}
          style={{ display: 'block', width: '100%', minHeight: '42px', marginBottom: '12px' }}>
          <option value="all">All assets</option>
          <option value="mapped">Mapped</option>
          <option value="unmapped">Not mapped</option>
        </select>
      </div>
      <label className="shopfloor-search"><span className="visually-hidden">Search assets</span>
        <input autoFocus value={query} onChange={(event) => setQuery(event.target.value)}
          placeholder="Plant no., serial, description…" aria-label="Search assets" />
      </label>
      <div className="shopfloor-list" aria-live="polite">
        {listAssets.isLoading && <p>Loading assets…</p>}
        {listAssets.isError && <p className="error">{listAssets.error.message}</p>}
        {listAssets.data?.items.map((asset) => <button key={asset.id}
          className={`shopfloor-asset ${asset.id === selectedId ? 'is-selected' : ''}`}
          onClick={() => selectAsset(asset)}>
          <strong>{assetName(asset)}</strong><span>{asset.description}</span>
          <small>{[asset.asset_group, asset.location_name, asset.grid_position].filter(Boolean).join(' · ') || 'Location not recorded'}</small>
          <em>{hasPosition(asset) ? 'Mapped' : 'Not mapped'}</em>
        </button>)}
      </div>
      {selected && <section className="shopfloor-selection" style={{ textAlign: 'center' }}>
        <h3 style={{ textAlign: 'left' }}>{assetName(selected)}</h3><p>{selected.description}</p>
        {hasPosition(selected) ? <>{canEdit && <div className="shopfloor-actions" style={{ justifyContent: 'center' }}>
          <button onClick={() => setMoving(true)}>Move dot</button>
          <button className="secondary" onClick={() => {
            if (window.confirm(`Remove the map position for ${assetName(selected)}?`)) remove.mutate(selected.id);
          }}>Remove dot</button>
        </div>}<p className="hint">Its map position is highlighted.</p></> : canEdit
          ? <p className="hint">Click and drag to pan, or click the map to place the asset.</p>
          : <p className="hint">No shopfloor position has been saved.</p>}
        {(save.isError || remove.isError) && <p className="error">{(save.error || remove.error)?.message}</p>}
      </section>}
    </aside>
    <section className={`shopfloor-map ${placementMode ? 'is-placing' : ''}`}>
      {placementMode && <div className="shopfloor-map-caption"><span>Place {assetName(selected!)} on the map</span>
        <button className="secondary" onClick={cancelPlacement}>Cancel placement</button></div>}
      <div className={`shopfloor-stage ${zoom > MIN_ZOOM ? 'is-pannable' : ''}`} ref={stage}
        onWheel={wheel} onPointerDown={pointerDown} onPointerMove={pointerMove}
        onPointerUp={pointerEnd} onPointerCancel={pointerEnd} onClick={place}>
        <div className="shopfloor-canvas" ref={canvas} style={canvasStyle}
          role={placementMode ? 'button' : undefined}
          aria-label={placementMode ? 'Click the shopfloor map to save the asset position' : undefined}>
          <img src="/Shopfloor_full_with_external.png" alt="Gartcosh shopfloor plan" draggable={false}
            onDragStart={(event) => event.preventDefault()} />
          {mapAssets.data?.items.filter(hasPosition).map((asset) => <button key={asset.id}
            className={`shopfloor-dot status-${asset.map_compliance_status} ${asset.id === selectedId ? 'is-blinking' : ''}`}
            style={{ left: `${asset.x_percent}%`, top: `${asset.y_percent}%` }}
            onPointerDown={(event) => event.stopPropagation()}
            onClick={(event) => { event.stopPropagation(); selectAsset(asset); setPinnedTooltipId(asset.id); }}
            onMouseEnter={() => setHoveredId(asset.id)} onMouseLeave={() => setHoveredId(null)}
            onFocus={() => setHoveredId(asset.id)} onBlur={() => setHoveredId(null)}
            aria-label={`Show ${assetName(asset)}: ${complianceStatusLabel(asset.map_compliance_status)}`} />)}
          {placementMode && <div className="shopfloor-plus" aria-hidden="true">+</div>}
          {tooltip && hasPosition(tooltip) && <div className="shopfloor-tooltip"
            style={{ left: `${tooltip.x_percent}%`, top: `${tooltip.y_percent}%` }}>
            <strong>{assetName(tooltip)}</strong><span>{tooltip.description}</span>
            <span>{[tooltip.asset_group, tooltip.location_name, tooltip.grid_position].filter(Boolean).join(' · ')}</span>
            <span>Status: {complianceStatusLabel(tooltip.map_compliance_status)}</span>
            <span>Next due: {tooltip.next_due_on ?? 'Not recorded'}</span>
          </div>}
        </div>
        <div className="shopfloor-legend" aria-label="Asset compliance status">
          <span><i className="status-ok" />No action needed</span><span><i className="status-warning" />Attention needed</span>
          <span><i className="status-critical" />Action required</span><span><i className="status-unknown" />No inspection date</span>
        </div>
        <div className="shopfloor-zoom" aria-label="Map zoom controls">
          <button type="button" className="secondary" onPointerDown={(event) => event.stopPropagation()}
            onClick={(event) => { event.stopPropagation(); setMapZoom(zoom - ZOOM_STEP); }}
            disabled={zoom <= MIN_ZOOM} aria-label="Zoom out">−</button>
          <button type="button" className="secondary shopfloor-zoom-reset" onPointerDown={(event) => event.stopPropagation()}
            onClick={(event) => { event.stopPropagation(); setMapZoom(MIN_ZOOM); setMapPan({ x: 0, y: 0 }); }}
            disabled={zoom === MIN_ZOOM} aria-label="Reset zoom">100%</button>
          <button type="button" className="secondary" onPointerDown={(event) => event.stopPropagation()}
            onClick={(event) => { event.stopPropagation(); setMapZoom(zoom + ZOOM_STEP); }}
            disabled={zoom >= MAX_ZOOM} aria-label="Zoom in">+</button>
        </div>
      </div>
    </section>
  </section>;
}
