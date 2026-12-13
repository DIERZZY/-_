import type { BookingStatus, Stop, TripStatus } from "./types";

const rubles = new Intl.NumberFormat("ru-RU", { style: "currency", currency: "RUB", maximumFractionDigits: 2, minimumFractionDigits: 0 });

export function money(minor: number): string {
  return rubles.format(minor / 100);
}

export function stopTime(stop: Pick<Stop, "planned_at" | "place">, detailed = false): string {
  if (!stop.planned_at) return "Время уточняется";
  return new Intl.DateTimeFormat("ru-RU", {
    timeZone: stop.place.timezone,
    hour: "2-digit",
    minute: "2-digit",
    ...(detailed ? { month: "short", day: "numeric" } : {}),
  }).format(new Date(stop.planned_at));
}

export function localDate(timeZone: string, value = new Date()): string {
  return new Intl.DateTimeFormat("sv-SE", { timeZone, year: "numeric", month: "2-digit", day: "2-digit" }).format(value);
}

export function duration(seconds: number | null): string {
  if (seconds === null) return "";
  const minutes = Math.round(seconds / 60);
  const hours = Math.floor(minutes / 60);
  const remainder = minutes % 60;
  return [hours ? hours + " ч" : "", remainder || !hours ? remainder + " мин" : ""].filter(Boolean).join(" ");
}

export function seatLabel(count: number): string {
  const last = count % 10;
  const teen = count % 100 >= 11 && count % 100 <= 14;
  return teen ? "мест" : last === 1 ? "место" : last >= 2 && last <= 4 ? "места" : "мест";
}

export const statusLabel: Record<TripStatus | BookingStatus, string> = {
  draft: "Черновик",
  published: "Опубликована",
  in_progress: "В пути",
  completed: "Завершена",
  cancelled: "Отменена",
  interrupted: "Прервана",
  requested: "На рассмотрении",
  confirmed: "Подтверждена",
  rejected: "Отклонена",
  expired: "Истекла",
  boarded: "Посадка состоялась",
  no_show: "Неявка",
};
