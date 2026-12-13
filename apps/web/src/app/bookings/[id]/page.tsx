import { notFound } from "next/navigation";
import { BookingScreen } from "./booking-screen";

export default async function BookingPage({ params, searchParams }: {
  params: Promise<{ id: string }>;
  searchParams: Promise<{ payment?: string | string[] }>;
}) {
  const [{ id }, { payment }] = await Promise.all([params, searchParams]);
  if (!/^[1-9]\d*$/.test(id)) notFound();
  return <BookingScreen id={id} returned={payment === "return"} />;
}
