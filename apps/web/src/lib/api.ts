"use client";

import { useCallback, useEffect, useState } from "react";

type ErrorBody = { message?: string; errors?: Record<string, string[]> };

export class ApiError extends Error {
  constructor(public readonly status: number, body?: ErrorBody) {
    super(body?.errors ? Object.values(body.errors).flat().join(" ") : body?.message || "Не удалось выполнить запрос. Попробуйте ещё раз.");
  }
}

function csrfCookie(): string | undefined {
  const prefix = "XSRF-TOKEN=";
  const cookie = document.cookie.split("; ").find((value) => value.startsWith(prefix));
  return cookie ? decodeURIComponent(cookie.slice(prefix.length)) : undefined;
}

type RequestOptions = {
  method?: string;
  body?: unknown;
  signal?: AbortSignal;
  key?: string;
};

export async function api<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const method = options.method ?? "GET";
  const change = method !== "GET" && method !== "HEAD";
  for (let attempt = 0; attempt < 2; attempt++) {
    // Обновляем CSRF cookie и повторяем запрос один раз, если сервер вернул 419.
    if (change && (!csrfCookie() || attempt === 1)) {
      const csrf = await fetch("/sanctum/csrf-cookie", { credentials: "same-origin", signal: options.signal });
      if (!csrf.ok) throw new ApiError(csrf.status);
    }

    const headers: Record<string, string> = { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" };
    if (options.body !== undefined) headers["Content-Type"] = "application/json";
    if (change) headers["X-XSRF-TOKEN"] = csrfCookie() ?? "";
    if (options.key) headers["Idempotency-Key"] = options.key;

    const response = await fetch("/api/v1" + path, {
      method,
      headers,
      credentials: "same-origin",
      cache: "no-store",
      signal: options.signal,
      body: options.body === undefined ? undefined : JSON.stringify(options.body),
    });

    if (change && response.status === 419 && attempt === 0) continue;
    if (response.status === 204) return undefined as T;
    const body = response.headers.get("content-type")?.includes("json") ? await response.json() : undefined;
    if (!response.ok) throw new ApiError(response.status, body);
    return body as T;
  }
  throw new ApiError(419, { message: "Сессия истекла. Обновите страницу." });
}

export function useApi<T>(path: string | null) {
  const [revision, setRevision] = useState(0);
  const [result, setResult] = useState<{ path: string; revision: number; data?: T; error?: Error }>();
  const refresh = useCallback(() => setRevision((value) => value + 1), []);

  useEffect(() => {
    if (!path) return;
    const controller = new AbortController();
    api<T>(path, { signal: controller.signal }).then(
      (data) => { if (!controller.signal.aborted) setResult({ path, revision, data }); },
      (error: Error) => { if (!controller.signal.aborted) setResult({ path, revision, error }); },
    );
    return () => controller.abort();
  }, [path, revision]);

  const current = result?.path === path ? result : undefined;
  return { data: current?.data, error: current?.revision === revision ? current?.error : undefined, loading: path !== null && current?.revision !== revision, refresh };
}
