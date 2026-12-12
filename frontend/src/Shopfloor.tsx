import { useMemo, useRef, useState, type MouseEvent, type PointerEvent, type WheelEvent } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { z } from 'zod';
import { api } from './api';
import './shopfloor.css';

const assetSchema = z.object({ id: z.string(), plant_number: z.string().nullable(), old_plant_number: z.string().nullable(), serial_number: z.string().nullable(), description: z.string(), asset_group: z.string().nullable(), location_name: z.string().nullable(), sub_location: z.string().nullable(), grid_position: z.string().nullable(), next_due_on: z.string().nullable(), x_percent: z.union([z.number(), z.string()]).nullable(), y_percent: z.union([z.number(), z.string()]).nullable() });
const mapSchema = z.object({ items: z.array(assetSchema) });
const MIN_ZOOM = 1;
const MAX_ZOOM = 3;
const ZOOM_STEP = 0.25;

type MapAsset = z.infer<typeof assetSchema>;
type Pan = { x: number; y: number };
type PointerPosition = { x: number; y: number };

function assetName(asset: MapAsset): string { return asset.plant_number || asset.old_plant_number || asset.description; }
function hasPosition(asset: MapAsset): boolean { return asset.x_percent !== null && asset.y_percent !== null; }
function pointerDistance(first: PointerPosition, second: PointerPosition): number { return Math.hypot(first.x - second.x, first.y - second.y); }

export function Shopfloor({ canEdit }: { canEdit: boolean }) {
  const [query, setQuery] = useState('');
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [moving, setMoving] = useState(false);
  const [hoveredId, setHoveredId] = useState<string | null>(null);
  const [zoom, setZoom] = useState(MIN_ZOOM);
  const [pan, setPan] = useState<Pan>({ x: 0, y: 0 });
  const canvas = useRef<HTMLDivElement>(null);
  const stage = useRef<HTMLDivElement>(null);
  const panRef = useRef<Pan>({ x: 0, y: 0 });
  const pointers = useRef(new Map<number, PointerPosition>());
  const dragStart = useRef<{ pointer: PointerPosition; pan: Pan } | null>(null);
  const pinchStart = useRef<{ distance: number; zoom: number } | null>(null);
  const suppressClick = useRef(false);
  const client = useQueryClient();

  const clampPan = (candidate: Pan, scale: number): Pan => {
    if (!canvas.current || !stage.current) return candidate;
    const horizontalLimit = Math.max(0, (canvas.current.offsetWidth * scale - stage.current.clientWidth) / 2);
    const verticalLimit = Math.max(0, (canvas.current.offsetHeight * scale - stage.current.clientHeight) / 2);
    return { x: Math.max(-horizontalLimit, Math.min(horizontalLimit, candidate.x)), y: Math.max(-verticalLimit, Math.min(verticalLimit, candidate.y)) };
  };
  const setMapPan = (candidate: Pan, scale = zoom) => {
    const next = clampPan(candidate, scale);
    panRef.current = next;
    setPan(next);
  };
  const setMapZoom = (candidate: number) => {
    const next = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, Math.round(candidate * 100) / 100));
    setZoom(next);
    setMapPan(panRef.current, next);
  };

  const assets = useQuery({ queryKey: ['shopfloor-assets', query], queryFn: async () => mapSchema.parse(await api(`shopfloor/assets?q=${encodeURIComponent(query)}`)) });
  const selected = useMemo(() => assets.data?.items.find(asset => asset.id === selectedId) ?? null, [assets.data, selectedId]);
  const save = useMutation({ mutationFn: ({ assetId, x, y }: { assetId: string; x: number; y: number }) => api('shopfloor/positions', { method: 'POST', body: JSON.stringify({ asset_id: assetId, x_percent: x, y_percent: y }) }), onSuccess: () => { setMoving(false); client.invalidateQueries({ queryKey: ['shopfloor-assets'] }); } });
  const remove = useMutation({ mutationFn: (assetId: string) => api(`shopfloor/positions/${assetId}`, { method: 'DELETE' }), onSuccess: () => { setMoving(false); client.invalidateQueries({ queryKey: ['shopfloor-assets'] }); } });
  const placementMode = canEdit && !!selected && (!hasPosition(selected) || moving);
  const hovered = assets.data?.items.find(asset => asset.id === hoveredId) ?? null;

  const place = (event: MouseEvent<HTMLDivElement>) => {
    if (suppressClick.current) { suppressClick.current = false; return; }
    if (!canEdit || !selected || (hasPosition(selected) && !moving) || !canvas.current) return;
    const bounds = canvas.current.getBoundingClientRect();
    const x = Math.max(0, Math.min(100, ((event.clientX - bounds.left) / bounds.width) * 100));
    const y = Math.max(0, Math.min(100, ((event.clientY - bounds.top) / bounds.height) * 100));
    save.mutate({ assetId: selected.id, x, y });
  };
  const handleWheel = (event: WheelEvent<HTMLDivElement>) => {
    if (!event.ctrlKey && !event.metaKey) return;
    event.preventDefault();
    suppressClick.current = true;
    setMapZoom(zoom + (event.deltaY < 0 ? ZOOM_STEP : -ZOOM_STEP));
  };
  const handlePointerDown = (event: PointerEvent<HTMLDivElement>) => {
    pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
    event.currentTarget.setPointerCapture(event.pointerId);
    if (pointers.current.size === 2) {
      const [first, second] = Array.from(pointers.current.values());
      pinchStart.current = { distance: pointerDistance(first, second), zoom };
      dragStart.current = null;
    } else if (!placementMode && zoom > MIN_ZOOM) dragStart.current = { pointer: { x: event.clientX, y: event.clientY }, pan: panRef.current };
  };
  const handlePointerMove = (event: PointerEvent<HTMLDivElement>) => {
    if (!pointers.current.has(event.pointerId)) return;
    pointers.current.set(event.pointerId, { x: event.clientX, y: event.clientY });
    if (pointers.current.size === 2 && pinchStart.current) {
      const [first, second] = Array.from(pointers.current.values());
      suppressClick.current = true;
      setMapZoom(pinchStart.current.zoom * (pointerDistance(first, second) / pinchStart.current.distance));
      return;
    }
    if (!placementMode && dragStart.current) {
      const deltaX = event.clientX - dragStart.current.pointer.x;
      const deltaY = event.clientY - dragStart.current.pointer.y;
      if (Math.abs(deltaX) > 2 || Math.abs(deltaY) > 2) suppressClick.current = true;
      setMapPan({ x: dragStart.current.pan.x + deltaX, y: dragStart.current.pan.y + deltaY });
    }
  };
  const handlePointerEnd = (event: PointerEvent<HTMLDivElement>) => {
    pointers.current.delete(event.pointerId);
    pinchStart.current = null;
    if (pointers.current.size === 1 && !placementMode && zoom > MIN_ZOOM) {
      const remaining = Array.from(pointers.current.values())[0];
      dragStart.current = { pointer: remaining, pan: panRef.current };
    } else dragStart.current = null;
  };

  return <section className="shopfloor" aria-label="Shopfloor asset map">
    <aside className="shopfloor-sidebar"><div className="shopfloor-heading"><div className="shopfloor-heading-row"><h2>Shopfloor map</h2><a className="shopfloor-back" href="/" aria-label="Return to asset register" title="Asset register">←</a></div><p>Search and select an active asset.</p></div><label className="shopfloor-search">Search assets<input autoFocus value={query} onChange={event => setQuery(event.target.value)} placeholder="Plant no., serial, description…"/></label><div className="shopfloor-list" aria-live="polite">{assets.isLoading && <p>Loading assets…</p>}{assets.isError && <p className="error">{assets.error.message}</p>}{assets.data?.items.map(asset => <button key={asset.id} className={`shopfloor-asset ${asset.id === selectedId ? 'is-selected' : ''}`} onClick={() => { setSelectedId(asset.id); setMoving(false); }}><strong>{assetName(asset)}</strong><span>{asset.description}</span><small>{[asset.asset_group, asset.location_name, asset.grid_position].filter(Boolean).join(' · ') || 'Location not recorded'}</small><em>{hasPosition(asset) ? 'Mapped' : 'Not mapped'}</em></button>)}</div>{selected && <section className="shopfloor-selection"><h3>{assetName(selected)}</h3><p>{selected.description}</p>{hasPosition(selected) ? <>{canEdit && <div className="shopfloor-actions"><button onClick={() => setMoving(true)}>Move dot</button><button className="secondary" onClick={() => { if (window.confirm(`Remove the map position for ${assetName(selected)}?`)) remove.mutate(selected.id); }}>Remove dot</button></div>}<p className="hint">Its map position is highlighted.</p></> : canEdit ? <p className="hint">Click the large + on the map, then click the asset’s location.</p> : <p className="hint">No shopfloor position has been saved.</p>}{(save.isError || remove.isError) && <p className="error">{(save.error || remove.error)?.message}</p>}</section>}</aside>
    <section className={`shopfloor-map ${placementMode ? 'is-placing' : ''}`}>{placementMode && <div className="shopfloor-map-caption"><span>Place {assetName(selected!)} on the map</span><button className="secondary" onClick={() => setMoving(false)}>Cancel placement</button></div>}<div className={`shopfloor-stage ${zoom > MIN_ZOOM && !placementMode ? 'is-pannable' : ''}`} ref={stage} onWheel={handleWheel} onPointerDown={handlePointerDown} onPointerMove={handlePointerMove} onPointerUp={handlePointerEnd} onPointerCancel={handlePointerEnd}><div className="shopfloor-canvas" ref={canvas} style={{ transform: `translate3d(${pan.x}px, ${pan.y}px, 0) scale(${zoom})` }} onClick={place} role={placementMode ? 'button' : undefined} aria-label={placementMode ? 'Click the shopfloor map to save the asset position' : undefined}><img src="/Shopfloor_full_with_external.png" alt="Gartcosh shopfloor plan"/>{assets.data?.items.filter(hasPosition).map(asset => <button key={asset.id} className={`shopfloor-dot ${asset.id === selectedId ? 'is-blinking' : ''}`} style={{ left: `${asset.x_percent}%`, top: `${asset.y_percent}%` }} onPointerDown={event => event.stopPropagation()} onClick={event => { event.stopPropagation(); setSelectedId(asset.id); setMoving(false); }} onMouseEnter={() => setHoveredId(asset.id)} onMouseLeave={() => setHoveredId(null)} onFocus={() => setHoveredId(asset.id)} onBlur={() => setHoveredId(null)} aria-label={`Show ${assetName(asset)} on the map`}/>) }{placementMode && <div className="shopfloor-plus" aria-hidden="true">+</div>}{hovered && hasPosition(hovered) && <div className="shopfloor-tooltip" style={{ left: `${hovered.x_percent}%`, top: `${hovered.y_percent}%` }}><strong>{assetName(hovered)}</strong><span>{hovered.description}</span><span>{[hovered.asset_group, hovered.location_name, hovered.grid_position].filter(Boolean).join(' · ')}</span><span>Next due: {hovered.next_due_on ?? 'Not recorded'}</span></div>}</div><div className="shopfloor-zoom" aria-label="Map zoom controls"><button type="button" className="secondary" onPointerDown={event => event.stopPropagation()} onClick={() => setMapZoom(zoom - ZOOM_STEP)} disabled={zoom <= MIN_ZOOM} aria-label="Zoom out">−</button><button type="button" className="secondary shopfloor-zoom-reset" onPointerDown={event => event.stopPropagation()} onClick={() => { setMapZoom(MIN_ZOOM); setMapPan({ x: 0, y: 0 }, MIN_ZOOM); }} disabled={zoom === MIN_ZOOM} aria-label="Reset zoom">100%</button><button type="button" className="secondary" onPointerDown={event => event.stopPropagation()} onClick={() => setMapZoom(zoom + ZOOM_STEP)} disabled={zoom >= MAX_ZOOM} aria-label="Zoom in">+</button></div></div></section>
  </section>;
}
