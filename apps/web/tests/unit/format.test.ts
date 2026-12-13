import { describe, expect, it } from "vitest";
import { duration, localDate, money, seatLabel, stopTime } from "../../src/lib/format";

describe("Trip display", () => {
  it("uses rubles and keeps kopecks", () => {
    expect(money(78_000).replace(/\s/g, " ")).toBe("780 ₽");
    expect(money(78_021).replace(/\s/g, " ")).toBe("780,21 ₽");
  });
  it("formats the departure in the pickup city time zone", () => {
    const planned_at = "2026-12-12T19:30:00Z";
    expect(stopTime({ planned_at, place: { timezone: "Asia/Yekaterinburg" } } as Parameters<typeof stopTime>[0])).toBe("00:30");
    expect(localDate("Asia/Yekaterinburg", new Date(planned_at))).toBe("2026-12-13");
    expect(localDate("Europe/Moscow", new Date(planned_at))).toBe("2026-12-12");
  });
  it("agrees with Russian pluralization and handles short intervals", () => {
    expect([1, 2, 5, 11, 21, 24].map(seatLabel)).toEqual(["место", "места", "мест", "мест", "место", "места"]);
    expect(duration(4500)).toBe("1 ч 15 мин");
    expect(duration(0)).toBe("0 мин");
    expect(duration(null)).toBe("");
  });
});
