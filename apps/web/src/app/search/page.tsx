import type { Metadata } from "next";
import { SearchResults } from "./search-results";

export const metadata: Metadata = { title: "Поиск поездок" };

export default async function SearchPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const values = await searchParams;
  const read = (key: string) => typeof values[key] === "string" ? values[key] : undefined;
  return <SearchResults values={{ from_id: read("from_id"), to_id: read("to_id"), date: read("date"), seats: read("seats"), sort: read("sort"), page: read("page") }} />;
}
