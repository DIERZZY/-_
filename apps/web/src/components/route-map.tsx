"use client";

import { useEffect, useRef, useState } from "react";
import maplibregl, { type StyleSpecification } from "maplibre-gl";
import { Protocol } from "pmtiles";
import type { Coordinates } from "@/lib/types";
import "maplibre-gl/dist/maplibre-gl.css";

let protocolReady = false;

const colors = { ground: "#edf0e3", water: "#a7c7c7", road: "#fcfcf6", park: "#d8e5ce", route: "#bb4729" };

function mapStyle(url: string): StyleSpecification {
  return {
    version: 8,
    sources: { base: { type: "vector", url: "pmtiles://" + url, attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a> · Protomaps' } },
    layers: [
      { id: "background", type: "background", paint: { "background-color": colors.ground } },
      { id: "land-cover", type: "fill", source: "base", "source-layer": "landcover", paint: { "fill-color": colors.park, "fill-opacity": .55 } },
      { id: "water", type: "fill", source: "base", "source-layer": "water", paint: { "fill-color": colors.water } },
      { id: "roads", type: "line", source: "base", "source-layer": "roads", paint: { "line-color": colors.road, "line-width": ["interpolate", ["linear"], ["zoom"], 5, .4, 12, 2.5, 16, 5] } },
    ],
  };
}

export default function RouteMap({ points, geometry, onPick, label = "Карта маршрута" }: {
  points: Coordinates[];
  geometry?: Coordinates[];
  onPick?: (point: Coordinates) => void;
  label?: string;
}) {
  const element = useRef<HTMLDivElement>(null);
  const picker = useRef(onPick);
  const [unavailable, setUnavailable] = useState(false);
  const [tilesFailed, setTilesFailed] = useState(false);
  const [ready, setReady] = useState(false);

  useEffect(() => { picker.current = onPick; }, [onPick]);

  useEffect(() => {
    if (!element.current) return;
    if (!protocolReady) {
      maplibregl.addProtocol("pmtiles", new Protocol().tile);
      protocolReady = true;
    }

    let map: maplibregl.Map;
    try {
      map = new maplibregl.Map({
        container: element.current,
        style: mapStyle(new URL("/maps/region.pmtiles", window.location.origin).href),
        center: points[0] ?? [60.6057, 56.8389],
        zoom: points.length === 1 ? 12 : 7,
        maxZoom: 17,
        scrollZoom: false,
        attributionControl: { compact: true },
      });
    } catch {
      queueMicrotask(() => setUnavailable(true));
      return;
    }

    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), "top-right");
    map.on("error", () => setTilesFailed(true));
    map.once("idle", () => setReady(true));
    map.on("load", () => {
      if (geometry && geometry.length > 1) {
        map.addSource("route", { type: "geojson", data: { type: "Feature", properties: {}, geometry: { type: "LineString", coordinates: geometry } } });
        map.addLayer({ id: "route", type: "line", source: "route", paint: { "line-color": colors.route, "line-width": 4 } });
      }

      map.addSource("stops", { type: "geojson", data: {
        type: "FeatureCollection",
        features: points.map((point) => ({ type: "Feature", properties: {}, geometry: { type: "Point", coordinates: point } })),
      } });
      map.addLayer({ id: "stops", type: "circle", source: "stops", paint: { "circle-radius": 7, "circle-color": "#254333", "circle-stroke-width": 2, "circle-stroke-color": "#fff" } });
      if (points.length > 1) {
        const bounds = new maplibregl.LngLatBounds();
        for (const point of points) bounds.extend(point);
        map.fitBounds(bounds, { padding: 45, duration: 0, maxZoom: 13 });
      }
    });
    map.on("click", (event) => picker.current?.([+event.lngLat.lng.toFixed(6), +event.lngLat.lat.toFixed(6)]));

    return () => map.remove();
  }, [points, geometry]);

  if (unavailable) return <p className="map-fallback" role="status">Карта недоступна на этом устройстве. Точки можно посмотреть или ввести в текстовом виде.</p>;
  return <div className="stack-sm">
    <div className="map-frame" role="region" aria-label={label} aria-busy={!ready && !tilesFailed}><div ref={element} className="map-canvas" /></div>
    {tilesFailed && <p className="small muted" role="status">Подложка карты сейчас недоступна. Список остановок работает.</p>}
  </div>;
}
