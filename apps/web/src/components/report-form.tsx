"use client";

import { useState, type FormEvent } from "react";
import { api } from "@/lib/api";
import { Button } from "./ui/button";

export function ReportForm({ type, id }: { type: "trip" | "booking" | "review"; id: number }) {
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    setBusy(true);
    setError("");
    try {
      await api("/reports", { method: "POST", body: { target_type: type, target_id: id, body: new FormData(form).get("body") } });
      setMessage("Обращение принято.");
      form.reset();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Обращение не отправлено.");
    } finally {
      setBusy(false);
    }
  }

  return <details>
    <summary className="text-link cursor-pointer">Пожаловаться</summary>
    <form className="stack-sm mt-3" onSubmit={submit}>
      <label className="field">Что произошло?<textarea className="textarea" name="body" minLength={10} maxLength={1500} required /></label>
      <Button type="submit" variant="outline" disabled={busy || !!message}>{busy ? "Отправляем…" : "Отправить жалобу"}</Button>
      {message && <p className="success" role="status">{message}</p>}
      {error && <p className="alert" role="alert">{error}</p>}
    </form>
  </details>;
}
