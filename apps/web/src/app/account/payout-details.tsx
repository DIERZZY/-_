"use client";

import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { api, useApi } from "@/lib/api";
import type { PayoutDetails, Result } from "@/lib/types";

export function PayoutSettings() {
  const { data, error, refresh } = useApi<Result<PayoutDetails>>("/me/payout-details");
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [failure, setFailure] = useState("");
  const details = data?.data;

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = event.currentTarget;
    const removing = (event.nativeEvent as SubmitEvent).submitter?.getAttribute("value") === "remove";
    const fields = new FormData(form);
    const wallet = String(fields.get("wallet") ?? "").trim();
    setFailure("");
    setMessage("");
    if (!removing && !/^[0-9]{11,20}$/.test(wallet)) {
      setFailure("Введите номер кошелька ЮMoney цифрами.");
      return;
    }

    setBusy(true);
    try {
      await api("/me/payout-details", { method: "PATCH", body: { wallet: removing ? null : wallet, password: fields.get("password") } });
      form.reset();
      refresh();
      setMessage(removing ? "Кошелёк отключён для новых платежей." : "Кошелёк для выплат сохранён.");
    } catch (problem) {
      setFailure(problem instanceof Error ? problem.message : "Не удалось сохранить кошелёк.");
    } finally { setBusy(false); }
  }

  return <section className="panel stack">
    <h2>Выплаты за поездки</h2>
    <p>ЮKassa перечисляет деньги после завершения поездки на именной или идентифицированный кошелёк ЮMoney.</p>
    {details && <>
      {details.wallet_last_four && <p className="small muted">Подключён кошелёк •••• {details.wallet_last_four}.</p>}
      {details.platform_fee_bps !== null
        ? <p className="small muted">Доля сервиса при онлайн-оплате — {new Intl.NumberFormat("ru-RU").format(details.platform_fee_bps / 100)} %. Сумма выплаты видна в заявке.</p>
        : <p className="small muted">Онлайн-оплата ожидает подключения магазина ЮKassa.</p>}
      <form className="stack-sm" onSubmit={(event) => void save(event)}>
        <label className="field">Номер кошелька ЮMoney
          <input className="input" name="wallet" inputMode="numeric" autoComplete="off" maxLength={20} />
        </label>
        <label className="field">Пароль для настройки выплат
          <input className="input" name="password" type="password" autoComplete="current-password" required />
        </label>
        <div className="row">
          <Button type="submit" disabled={busy}>Сохранить кошелёк</Button>
          {details.wallet_last_four && <Button type="submit" value="remove" variant="quiet" disabled={busy}>Отключить кошелёк</Button>}
        </div>
      </form>
    </>}
    {message && <p className="success" role="status">{message}</p>}
    {(error || failure) && <p className="alert" role="alert">{error?.message ?? failure}</p>}
  </section>;
}
