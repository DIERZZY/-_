import { notFound } from "next/navigation";
import { TripDetail } from "./trip-detail";

export default async function TripPage({ params, searchParams }: {
  params: Promise<{ id: string }>;
  searchParams: Promise<{ from_stop_id?: string; to_stop_id?: string }>;
}) {
  const { id } = await params;
  if (!/^[1-9]\d*$/.test(id)) notFound();
  const selection = await searchParams;
  return <TripDetail id={id} from={selection.from_stop_id} to={selection.to_stop_id} />;
}
