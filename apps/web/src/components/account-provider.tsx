"use client";

import { createContext, useContext, type ReactNode } from "react";
import { useApi } from "@/lib/api";
import type { Result, User } from "@/lib/types";

const AccountContext = createContext<{ user?: User; loading: boolean; refresh: () => void }>({ loading: true, refresh: () => {} });

export function AccountProvider({ children }: { children: ReactNode }) {
  const { data, loading, refresh } = useApi<Result<User>>("/auth/me");
  return <AccountContext.Provider value={{ user: data?.data, loading, refresh }}>{children}</AccountContext.Provider>;
}

export function useAccount() {
  return useContext(AccountContext);
}
