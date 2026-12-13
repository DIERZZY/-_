"use client";

import Link from "next/link";
import { ArrowLeft, ArrowRight } from "lucide-react";
import { useRouter } from "next/navigation";
import { SearchForm } from "@/components/search-form";
import { TripCard } from "@/components/trip-card";
import { Button } from "@/components/ui/button";
import { useApi } from "@/lib/api";
import type { Place, Rows, TripResults } from "@/lib/types";

export function SearchResults({ values }: { values: Record<string, string | undefined> }) {
  const router = useRouter();
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(values)) if (value) params.set(key, value);
  const { data, error, loading } = useApi<TripResults>("/trips?" + params.toString());
  const from = useApi<Rows<Place>>(values.from_id ? "/places?id=" + encodeURIComponent(values.from_id) : null);
  const to = useApi<Rows<Place>>(values.to_id ? "/places?id=" + encodeURIComponent(values.to_id) : null);
  function href(change: Record<string, string>) {
    const result = new URLSearchParams(params);
    for (const [key, value] of Object.entries(change)) result.set(key, value);
    return "/search?" + result.toString();
  }

  return <div className="site-width page stack">
    <div><h1 className="page-title">Найти поездку</h1><p className="lede">Выберите города, дату посадки и число мест.</p></div>
    {from.loading || to.loading ? <p className="muted" role="status">Загружаем параметры поиска…</p> :
      <SearchForm key={[values.from_id, values.to_id, values.date, values.seats, values.sort].join("/")}
        initial={{ from: from.data?.data[0], to: to.data?.data[0], date: values.date, seats: values.seats, sort: values.sort }} />}
    <div className="spread">
      <h2>{data ? "Поездки (" + data.meta.total + ")" : "Поездки"}</h2>
      <label className="field">Сортировка<select className="select" value={values.sort ?? "time"} onChange={(event) => router.push(href({ sort: event.target.value, page: "1" }))}>
        <option value="time">По времени выезда</option><option value="price">Сначала дешевле</option>
      </select></label>
    </div>
    {loading && <p className="muted" role="status">Ищем поездки…</p>}
    {error && <p className="alert" role="alert">{error.message}</p>}
    {data?.data.length === 0 && !loading && !error && <div className="panel stack-sm"><h3>Подходящих поездок пока нет</h3><p className="muted">Попробуйте другую дату или уменьшите число мест.</p></div>}
    <div className="trip-grid">{data?.data.map((trip) => <TripCard key={trip.id} trip={trip} />)}</div>
    {data && data.meta.last_page > 1 && <nav className="row" aria-label="Страницы результатов">
      {data.meta.current_page > 1 && <Button asChild variant="outline"><Link href={href({ page: String(data.meta.current_page - 1) })}><ArrowLeft size={17} aria-hidden="true" />Назад</Link></Button>}
      <span>{data.meta.current_page} из {data.meta.last_page}</span>
      {data.meta.current_page < data.meta.last_page && <Button asChild variant="outline"><Link href={href({ page: String(data.meta.current_page + 1) })}>Дальше<ArrowRight size={17} aria-hidden="true" /></Link></Button>}
    </nav>}
  </div>;
}
