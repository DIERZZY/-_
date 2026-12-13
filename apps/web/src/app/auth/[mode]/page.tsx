import { notFound } from "next/navigation";
import { AuthForm } from "../auth-form";
import { isAuthMode } from "../auth-modes";

export default async function AccountAuthPage({ params, searchParams }: {
  params: Promise<{ mode: string }>;
  searchParams: Promise<{ next?: string; email?: string; token?: string }>;
}) {
  const { mode } = await params;
  if (!isAuthMode(mode)) notFound();
  const query = await searchParams;
  return <AuthForm mode={mode} target={query.next} initialEmail={query.email} token={query.token} />;
}
