"use client";

import { ArrowUpRight, CircleUserRound, Plus, Route } from "lucide-react";
import Link from "next/link";
import { useAccount } from "./account-provider";
import { Button } from "./ui/button";

export function SiteHeader() {
  const { user, loading } = useAccount();
  const accountLabel = loading || user ? "Кабинет" : "Войти";
  return <header className="site-header">
    <div className="site-width header-inner">
      <Link href="/" className="wordmark" aria-label="По пути, главная"><span className="logo-mark"><Route size={21} aria-hidden="true" /></span>по пути<span className="wordmark-period">.</span></Link>
      <nav aria-label="Навигация" className="header-nav">
        <Link href="/search">Найти поездку</Link>
        <Button asChild variant="outline" className="header-offer"><Link href="/offer"><Plus size={18} aria-hidden="true" /><span>Предложить поездку</span></Link></Button>
        <Link className="account-link" href={user ? "/account" : "/auth/login"} aria-label={accountLabel}><CircleUserRound size={23} aria-hidden="true" /><span>{accountLabel}</span></Link>
      </nav>
    </div>
  </header>;
}

export function SiteFooter() {
  return <footer className="site-footer">
    <div className="site-width footer-inner">
      <Link href="/" className="wordmark"><span className="logo-mark"><Route size={21} aria-hidden="true" /></span>по пути<span className="wordmark-period">.</span></Link>
      <nav aria-label="Информация о сервисе"><Link href="/info/terms">Условия сервиса <ArrowUpRight size={14} aria-hidden="true" /></Link><Link href="/info/privacy">Персональные данные <ArrowUpRight size={14} aria-hidden="true" /></Link></nav>
    </div>
  </footer>;
}
