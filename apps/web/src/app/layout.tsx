import type { Metadata } from "next";
import type { ReactNode } from "react";
import { AccountProvider } from "@/components/account-provider";
import { SiteFooter, SiteHeader } from "@/components/site-shell";
import "@fontsource-variable/golos-text";
import "./globals.css";

export const metadata: Metadata = {
  title: { default: "По пути — поездки с попутчиками", template: "%s · По пути" },
  description: "Найдите место в машине или предложите совместную поездку по России.",
};

export default function RootLayout({ children }: { children: ReactNode }) {
  return <html lang="ru"><body>
    <a className="skip-link" href="#main-content">К содержанию</a>
    <AccountProvider>
      <SiteHeader />
      <main id="main-content" tabIndex={-1}>{children}</main>
      <SiteFooter />
    </AccountProvider>
  </body></html>;
}
