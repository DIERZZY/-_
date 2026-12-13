"use client";

import { CarFront, Plus } from "lucide-react";
import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { VehicleFields, vehicleFromForm } from "@/components/vehicle-fields";
import { api, useApi } from "@/lib/api";
import type { Rows, Vehicle } from "@/lib/types";

export function VehiclePanel() {
  const { data, error, loading, refresh } = useApi<Rows<Vehicle>>("/vehicles");
  const [editing, setEditing] = useState<Vehicle | "new" | null>(null);
  const [archiveError, setArchiveError] = useState("");

  async function archive(id: number) {
    if (!window.confirm("Убрать автомобиль из профиля?")) return;
    setArchiveError("");
    try {
      await api("/vehicles/" + id, { method: "DELETE" });
      refresh();
    } catch (failure) {
      setArchiveError(failure instanceof Error ? failure.message : "Автомобиль не архивирован.");
    }
  }

  return <section className="stack"><div className="spread"><h2>Автомобили</h2><Button type="button" onClick={() => setEditing("new")}><Plus size={18} aria-hidden="true" />Добавить автомобиль</Button></div>
    {loading && <p className="muted" role="status">Загружаем автомобили…</p>}
    {(error || archiveError) && <p className="alert" role="alert">{error?.message ?? archiveError}</p>}
    {editing && <VehicleForm key={editing === "new" ? "new" : editing.id} item={editing === "new" ? undefined : editing}
      close={() => setEditing(null)} saved={() => { setEditing(null); refresh(); }} />}
    {!editing && data?.data.length === 0 && <p className="panel muted">Добавьте автомобиль, чтобы публиковать поездки.</p>}
    {data?.data.map((item) => <article className="panel stack-sm" key={item.id}>
      <h3 className="row"><CarFront size={21} aria-hidden="true" />{item.make} {item.model}</h3>
      <p className="muted">{item.color} · Мест {item.seats} · {item.consumption_ml / 1000} л/100 км</p>
      <div className="row"><Button variant="outline" type="button" onClick={() => setEditing(item)}>Редактировать</Button>
        <Button variant="quiet" type="button" onClick={() => void archive(item.id)}>Убрать из профиля</Button></div>
    </article>)}
  </section>;
}

function VehicleForm({ item, close, saved }: { item?: Vehicle; close: () => void; saved: () => void }) {
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const body = vehicleFromForm(new FormData(event.currentTarget));
    setBusy(true);
    setError("");
    try {
      await api(item ? "/vehicles/" + item.id : "/vehicles", { method: item ? "PATCH" : "POST", body });
      saved();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Автомобиль не сохранён.");
    } finally { setBusy(false); }
  }
  return <form className="panel stack narrow" aria-label="Данные автомобиля" onSubmit={submit}>
    <h3>{item ? "Редактирование автомобиля" : "Новый автомобиль"}</h3>
    <VehicleFields vehicle={item} disabled={busy} />
    <div className="row"><Button type="submit" disabled={busy}>Сохранить автомобиль</Button><Button type="button" variant="quiet" onClick={close}>Закрыть</Button></div>
    {error && <p className="alert" role="alert">{error}</p>}
  </form>;
}
