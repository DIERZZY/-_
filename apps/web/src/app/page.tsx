import Image from "next/image";
import Link from "next/link";
import { ArrowUpRight, MapPin } from "lucide-react";
import { RecentTrips } from "@/components/recent-trips";
import { SearchForm } from "@/components/search-form";
import { Button } from "@/components/ui/button";

export default function Home() {
  return <>
    <section className="site-width" aria-labelledby="home-title">
      <div className="hero">
        <div className="hero-text">
          <div className="eyebrow"><MapPin size={16} aria-hidden="true" /> Междугородние поездки</div>
          <h1 id="home-title">Найдите поездку с попутчиками</h1>
          <p className="lede">Забронируйте место по своему маршруту и разделите расходы на дорогу.</p>
        </div>
        <div className="hero-photo">
          <Image src="/images/ural-road.png" alt="" fill preload sizes="(max-width: 640px) 100vw, 55vw" />
        </div>
      </div>
      <div className="hero-search"><SearchForm /></div>
    </section>
    <RecentTrips />
    <section className="site-width home-offer" aria-labelledby="offer-title">
      <div><h2 id="offer-title">Есть свободное место в машине?</h2><p className="lede">Укажите маршрут, остановки и время выезда, чтобы пассажиры могли подать заявку.</p></div>
      <Button asChild variant="outline"><Link href="/offer">Предложить поездку <ArrowUpRight size={18} aria-hidden="true" /></Link></Button>
    </section>
  </>;
}
