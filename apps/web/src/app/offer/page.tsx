import type { Metadata } from "next";
import { TripOffer } from "./trip-offer";

export const metadata: Metadata = { title: "Предложить поездку" };

export default async function OfferPage({ searchParams }: { searchParams: Promise<{ trip_id?: string }> }) {
  const { trip_id } = await searchParams;
  return <TripOffer id={trip_id && /^[1-9]\d*$/.test(trip_id) ? trip_id : undefined} />;
}
