"use client";

import { CreditCard } from "lucide-react";
import { useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { api } from "@/lib/api";
import { money } from "@/lib/format";
import type { Booking, Result } from "@/lib/types";

const labels: Record<Booking["payment"]["status"], string> = {
  direct: "Расчёт напрямую с водителем.",
  creating: "ЮKassa готовит оплату.",
  pending: "Ожидаем подтверждение платежа от ЮKassa.",
  paid: "Оплата подтверждена. Деньги удерживаются в сделке до завершения поездки.",
  canceled: "Онлайн-платёж отменён.",
  payout_pending: "Выплата водителю обрабатывается.",
  paid_out: "Выплата водителю выполнена.",
  payout_failed: "Выплата отклонена. Водитель может уточнить данные кошелька и повторить запрос.",
  refund_pending: "Возврат пассажиру обрабатывается.",
  refunded: "Оплата возвращена пассажиру.",
  refund_failed: "Возврат требует проверки. Свяжитесь с модератором через заявку.",
  review: "Платёж проверяется. Дождитесь результата перед расчётом.",
  settlement_review: "Результат выплаты или возврата требует проверки. Свяжитесь с модератором через заявку.",
};

export function BookingPayment({ booking, returned, refresh }: { booking: Booking; returned: boolean; refresh: () => void }) {
  const payment = booking.payment;
  const endpoint = "/bookings/" + booking.id + "/payment";
  const checkedReturn = useRef(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!returned || !payment.can_refresh || checkedReturn.current) return;
    const request = new AbortController();
    void api(endpoint + "/refresh", { method: "POST", signal: request.signal }).then(() => {
      if (request.signal.aborted) return;
      checkedReturn.current = true;
      refresh();
    }, (failure: Error) => {
      if (request.signal.aborted) return;
      checkedReturn.current = true;
      setError(failure.message);
    });
    return () => request.abort();
  }, [endpoint, payment.can_refresh, refresh, returned]);

  async function change(action: "" | "/refresh" | "/retry-payout") {
    setError("");
    setBusy(true);
    try {
      const { data } = await api<Result<Booking>>(endpoint + action, { method: "POST" });
      if (action === "" && data.payment.checkout_url) window.location.assign(data.payment.checkout_url);
      refresh();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : "Не удалось обновить оплату.");
      refresh();
    } finally { setBusy(false); }
  }

  return <section className="stack-sm group-border" aria-label="Оплата поездки">
    <h3>Оплата</h3>
    <p className="small muted" role="status">{labels[payment.status]}</p>
    {payment.test && (payment.can_pay || payment.status !== "direct") && <p className="small muted">Тестовый режим ЮKassa.</p>}
    {booking.role === "driver" && payment.payout_minor !== null && <p className="small">Выплата на кошелёк ЮMoney при онлайн-оплате — {money(payment.payout_minor)}.</p>}
    {booking.role === "passenger" && booking.status === "confirmed" && payment.status === "direct" && !payment.can_pay &&
      <p className="small muted">{payment.enabled ? "ЮKassa доступна для поездок с подключёнными выплатами." : "Онлайн-оплата временно недоступна."}</p>}
    {booking.role === "passenger" && booking.status === "confirmed" && payment.status === "canceled" &&
      <p className="small muted">Можно рассчитаться напрямую с водителем.</p>}
    {payment.can_pay && <Button type="button" disabled={busy} onClick={() => void change("")}>
      <CreditCard size={17} aria-hidden="true" />{payment.status === "pending" ? "Продолжить оплату" : "Оплатить через ЮKassa"}
    </Button>}
    {payment.can_refresh && <Button type="button" variant="outline" disabled={busy} onClick={() => void change("/refresh")}>Проверить оплату</Button>}
    {payment.can_retry_payout && <Button type="button" variant="outline" disabled={busy} onClick={() => void change("/retry-payout")}>Повторить выплату</Button>}
    {error && <p className="alert" role="alert">{error}</p>}
  </section>;
}
