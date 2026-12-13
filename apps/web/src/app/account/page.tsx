import type { Metadata } from "next";
import { AccountScreen } from "./account-screen";

export const metadata: Metadata = { title: "Личный кабинет" };

export default async function AccountPage({ searchParams }: { searchParams: Promise<{ tab?: string }> }) {
  const { tab } = await searchParams;
  return <AccountScreen tab={tab ?? "bookings"} />;
}
