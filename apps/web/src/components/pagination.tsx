"use client";

import { Button } from "@/components/ui/button";

export function Pagination({ page, last, set, label = "Страницы" }: {
  page: number;
  last: number;
  set: (page: number) => void;
  label?: string;
}) {
  if (last < 2) return null;
  return <nav className="row" aria-label={label}>
    <Button type="button" variant="outline" disabled={page <= 1} onClick={() => set(page - 1)}>Назад</Button>
    <span>{page} из {last}</span><Button type="button" variant="outline" disabled={page >= last} onClick={() => set(page + 1)}>Дальше</Button>
  </nav>;
}
