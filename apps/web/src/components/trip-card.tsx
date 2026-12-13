import { ArrowRight, Clock3, Star, UsersRound } from "lucide-react";
import Link from "next/link";
import { duration, money, seatLabel, stopTime } from "@/lib/format";
import type { Trip } from "@/lib/types";

export function tripHref(trip: Trip): string {
  return "/trips/" + trip.id + "?from_stop_id=" + trip.segment.from.id + "&to_stop_id=" + trip.segment.to.id;
}

export function TripCard({ trip }: { trip: Trip }) {
  const { from, to, free_seats, price_minor } = trip.segment;
  return <Link href={tripHref(trip)} className="trip-card">
    <div className="spread">
      <div className="route-name">{from.place.name} <ArrowRight className="inline" size={14} aria-hidden="true" /> {to.place.name}</div>
      <ArrowRight size={19} aria-hidden="true" className="shrink-0 text-[var(--forest)]" />
    </div>
    <div className="card-meta">
      <span><Clock3 size={15} aria-hidden="true" /> {stopTime(from, true)}</span>
      <span><UsersRound size={15} aria-hidden="true" /> {free_seats} {seatLabel(free_seats)}</span>
      {trip.duration_s !== null && <span>{duration(trip.duration_s)}</span>}
    </div>
    <div className="card-foot spread">
      <div className="row" style={{ gap: 8 }}>
        <span className="avatar" aria-hidden="true">{trip.driver.name.slice(0, 1)}</span>
        <div><strong>{trip.driver.name}</strong>{trip.driver.rating !== null && <span className="small muted flex items-center gap-1"><Star size={12} aria-hidden="true" />{trip.driver.rating}</span>}</div>
      </div>
      <div className="text-right"><div className="trip-price">{money(price_minor)}</div><div className="trip-price-note">за место</div></div>
    </div>
  </Link>;
}
