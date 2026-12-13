"use client";

import Link from "next/link";
import { ArrowUpRight } from "lucide-react";
import { useApi } from "@/lib/api";
import type { TripResults } from "@/lib/types";
import { TripCard } from "./trip-card";

export function RecentTrips() {
  const { data, loading, error } = useApi<TripResults>("/trips?limit=3");
  return <section className="site-width home-section" aria-labelledby="recent-title">
    <div className="spread section-title"><h2 id="recent-title">Ближайшие поездки</h2><Link className="text-link row" href="/search">Все поездки <ArrowUpRight size={17} aria-hidden="true" /></Link></div>
    {loading && <p className="muted" role="status">Загружаем поездки…</p>}
    {error && <p className="alert" role="alert">Список поездок сейчас недоступен. Попробуйте обновить страницу.</p>}
    {!loading && !error && !data?.data.length && <div className="panel muted">Здесь появятся ближайшие опубликованные поездки.</div>}
    {data && <div className="trip-grid">{data.data.map((trip) => <TripCard key={trip.id} trip={trip} />)}</div>}
  </section>;
}
