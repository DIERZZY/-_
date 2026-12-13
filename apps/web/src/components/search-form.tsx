"use client";

import { Search } from "lucide-react";
import { useRouter } from "next/navigation";
import { useState, type FormEvent } from "react";
import { localDate, seatLabel } from "@/lib/format";
import type { Place } from "@/lib/types";
import { PlacePicker } from "./place-picker";
import { Button } from "./ui/button";

type SearchValues = { from?: Place; to?: Place; date?: string; seats?: string; sort?: string };

export function SearchForm({ initial = {} }: { initial?: SearchValues }) {
  const router = useRouter();
  const [from, setFrom] = useState<Place | null>(initial.from ?? null);
  const [to, setTo] = useState<Place | null>(initial.to ?? null);
  const [date, setDate] = useState(initial.date ?? "");
  const [seats, setSeats] = useState(initial.seats ?? "1");
  const [error, setError] = useState("");

  function search(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!from || !to || from.id === to.id) {
      setError("Выберите два разных города из списка.");
      return;
    }
    const values = new URLSearchParams({ from_id: "" + from.id, to_id: "" + to.id, seats, sort: initial.sort ?? "time" });
    if (date) values.set("date", date);
    setError("");
    router.push("/search?" + values.toString());
  }

  return <div>
    <form className="search-box" onSubmit={search} aria-label="Поиск поездок">
      <PlacePicker label="Откуда" value={from} onChange={setFrom} placeholder="Город отправления" />
      <PlacePicker label="Куда" value={to} onChange={setTo} placeholder="Город прибытия" />
      <label className="field"><span className="field-label">Дата поездки</span><input type="date" className="input"
        min={localDate(from?.timezone ?? "Europe/Moscow")} value={date} onChange={(event) => setDate(event.target.value)} /></label>
      <label className="field"><span className="field-label">Пассажиры</span><select className="select" value={seats} onChange={(event) => setSeats(event.target.value)}>
        {Array.from({ length: 8 }, (_, position) => position + 1).map((count) => <option key={count} value={count}>{count} {seatLabel(count)}</option>)}
      </select></label>
      <Button type="submit"><Search size={19} aria-hidden="true" />Найти поездку</Button>
    </form>
    {error && <p className="alert search-feedback" role="alert">{error}</p>}
  </div>;
}
