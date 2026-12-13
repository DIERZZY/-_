import { mkdir, unlink, writeFile } from "node:fs/promises";
import { join } from "node:path";
import AxeBuilder from "@axe-core/playwright";
import { expect, test, type APIRequestContext, type Locator, type Page } from "@playwright/test";
import type { Booking, Page as DataPage, Report, Result } from "../../src/lib/types";

const demoPassword = "Poputi-Demo-2026!";
const baseUrl = process.env.E2E_BASE_URL ?? "http://localhost:18080";
const mailUrl = process.env.E2E_MAIL_URL ?? "http://localhost:8025";
const captures = process.env.E2E_CAPTURE_DIR;

async function capture(page: Page, name: string, options: { area?: Locator; fullPage?: boolean } = {}) {
  if (!captures) return;
  await mkdir(captures, { recursive: true });
  await page.evaluate(() => document.fonts.ready);
  const screenshot = { animations: "disabled" as const, path: join(captures, name + ".png") };
  if (options.area) {
    await options.area.screenshot(screenshot);
    return;
  }
  if (options.fullPage === false) await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({ ...screenshot, fullPage: options.fullPage ?? true });
}

async function messageLink(request: APIRequestContext, email: string, part: string, excluded?: string) {
  let link = "";
  await expect.poll(async () => {
    const inbox = await request.get(mailUrl + "/api/v1/messages");
    if (!inbox.ok()) return "";
    const listed = await inbox.json() as { messages?: { ID: string; To: { Address: string }[] }[] };
    for (const mail of listed.messages ?? []) {
      if (!mail.To?.some((recipient) => recipient.Address === email)) continue;
      const read = await request.get(mailUrl + "/api/v1/message/" + mail.ID);
      if (!read.ok()) continue;
      const body = await read.json() as { HTML?: string; Text?: string };
      const links = (body.HTML ?? body.Text ?? "").match(/https?:\/\/[^\s"'<>]+/g) ?? [];
      const selected = links.map((candidate) => candidate.replaceAll("&amp;", "&"))
        .find((candidate) => candidate.includes(part) && candidate !== excluded);
      if (selected) {
        link = selected;
        return link;
      }
    }
    return "";
  }, { timeout: 20_000 }).not.toBe("");
  return link;
}

async function signUp(page: Page, request: APIRequestContext, email: string, name: string) {
  await page.goto("/auth/register");
  await page.getByLabel("Имя", { exact: true }).fill(name);
  await page.getByLabel("Электронная почта").fill(email);
  await page.getByLabel("Пароль", { exact: false }).first().fill(demoPassword);
  await page.getByLabel("Повторите пароль").fill(demoPassword);
  await page.getByRole("checkbox").check();
  await page.getByRole("button", { name: "Зарегистрироваться" }).click();
  await expect(page.getByRole("heading", { name: "Подтвердите почту" })).toBeVisible();
  const link = await messageLink(request, email, "/email/verify/");
  await page.goto(link);
  await expect(page.getByRole("heading", { name: "Мои брони" })).toBeVisible();
}

async function login(page: Page, email: string, password = demoPassword) {
  await page.goto("/auth/login");
  await page.getByLabel("Электронная почта").fill(email);
  await page.getByLabel("Пароль", { exact: true }).fill(password);
  await page.getByRole("button", { name: "Войти", exact: true }).click();
  await expect(page.getByRole("heading", { name: "Личный кабинет" })).toBeVisible();
}

async function place(page: Page, label: string, name: string) {
  await page.getByRole("combobox", { name: label, exact: true }).fill(name);
  await page.getByRole("option").filter({ hasText: name }).first().click();
}

function localDeparture(value: Date) {
  const stamp = new Intl.DateTimeFormat("sv-SE", {
    timeZone: "Asia/Yekaterinburg", year: "numeric", month: "2-digit", day: "2-digit",
    hour: "2-digit", minute: "2-digit", hourCycle: "h23",
  }).format(value);
  return stamp.replace(" ", "T");
}

test("public pages, keyboard and layout", async ({ page, browserName }, testInfo) => {
  await page.goto("/");
  await expect(page.getByRole("heading", { name: "Найдите поездку с попутчиками" })).toBeVisible();
  await expect(page.locator(".trip-card").first()).toBeVisible();
  const skip = page.getByRole("link", { name: "К содержанию" });
  if (browserName === "webkit") {
    // Safari can be configured to omit links from plain Tab traversal.
    await skip.focus();
  } else {
    await page.keyboard.press("Tab");
  }
  await expect(skip).toBeFocused();
  await page.keyboard.press("Enter");
  await expect(page.locator("main")).toBeFocused();
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
  expect(overflow).toBe(false);
  if (["chromium", "mobile"].includes(testInfo.project.name)) {
    await page.getByRole("heading", { name: "Найдите поездку с попутчиками" }).click();
    await capture(page, testInfo.project.name === "mobile" ? "home-mobile" : "home-desktop");
  }
  await page.locator(".trip-card").first().click();
  await expect(page.getByRole("heading", { name: "Маршрут" })).toBeVisible();
  await expect(page.getByRole("link", { name: "Войти и подать заявку" })).toBeVisible();
});

test("accessibility of search, home and registration", async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== "chromium", "One desktop run for the accessibility rules");
  for (const url of ["/", "/search", "/auth/register"]) {
    await page.goto(url);
    await expect(page.locator("main h1")).toBeVisible();
    const result = await new AxeBuilder({ page }).withTags(["wcag2a", "wcag2aa", "wcag21a", "wcag21aa"]).analyze();
    expect(result.violations.map((violation) => ({ id: violation.id, nodes: violation.nodes.map((node) => node.target) }))).toEqual([]);
  }
});

test("browser registration, signed email verification, password reset and CSRF", async ({ page, request }, testInfo) => {
  test.skip(testInfo.project.name !== "chromium", "One full session workflow on the isolated test database");
  const email = "reset-" + Date.now() + "@example.test";
  await signUp(page, request, email, "Проверка почты");
  const crossSite = await page.request.patch("/api/v1/auth/me", {
    headers: { Accept: "application/json", Origin: "https://other.example.test", "Sec-Fetch-Site": "cross-site" },
    data: { name: "Изменение с чужого адреса" },
  });
  expect(crossSite.status()).toBe(419);
  await expect(page.getByText("Проверка почты", { exact: true })).toBeVisible();
  await page.getByRole("button", { name: "Выйти", exact: true }).click();
  await expect(page.getByRole("heading", { name: "Найдите поездку с попутчиками" })).toBeVisible();
  await page.goto("/auth/forgot");
  await page.getByLabel("Электронная почта").fill(email);
  await page.getByRole("button", { name: "Отправить ссылку" }).click();
  await expect(page.getByRole("status")).toContainText("ссылка");
  const reset = await messageLink(request, email, "/auth/reset?");
  await page.goto(reset);
  const password = "Changed-Poputi-2026!";
  await page.getByLabel("Пароль", { exact: false }).first().fill(password);
  await page.getByLabel("Повторите пароль").fill(password);
  await page.getByRole("button", { name: "Сохранить пароль" }).click();
  await expect(page.getByRole("status")).toContainText("Пароль обновлён");
  await login(page, email, password);
});

test("custom car, real route, booking, checkout return, trip completion and reviews", async ({ browser, request }, testInfo) => {
  test.skip(testInfo.project.name !== "chromium", "The controlled clock is shared by the test server");
  const clock = process.env.E2E_CLOCK_FILE;
  test.skip(!clock, "Start the application in testing mode with an isolated clock file");
  const driverContext = await browser.newContext({ baseURL: baseUrl, viewport: { width: 1440, height: 1000 } });
  const passengerContext = await browser.newContext({ baseURL: baseUrl });
  const driver = await driverContext.newPage();
  const passenger = await passengerContext.newPage();
  try {
    const now = new Date();
    const departure = new Date(now.getTime() + 40 * 60_000);
    const outbound = localDeparture(departure);
    await writeFile(clock!, now.toISOString());
    await signUp(driver, request, "driver-" + Date.now() + "@example.test", "Проверка поездки");
    await driver.goto("/account?tab=settings");
    await driver.getByLabel("Номер кошелька ЮMoney").fill("410011000003333");
    await driver.getByLabel("Пароль для настройки выплат").fill(demoPassword);
    await driver.getByRole("button", { name: "Сохранить кошелёк" }).click();
    await expect(driver.getByText("Подключён кошелёк •••• 3333.")).toBeVisible();
    await driver.goto("/offer");
    await driver.getByLabel("Марка", { exact: true }).fill("ГАЗ");
    await driver.getByLabel("Модель", { exact: true }).fill("Соболь NN");
    await driver.getByLabel("Цвет", { exact: true }).fill("Синий");
    await driver.getByRole("button", { name: "Добавить остановку" }).click();
    await driver.getByLabel(/Дата и время выезда/).fill(outbound);
    const cities = ["Екатеринбург", "Каменск-Уральский", "Курган"];
    for (const [index, city] of cities.entries()) {
      await place(driver, "Город " + (index + 1), city);
      await driver.getByLabel("Место встречи " + (index + 1), { exact: true }).fill("Главный вход, " + city);
    }
    const tileRange = driver.waitForResponse((response) => new URL(response.url()).pathname === "/maps/region.pmtiles" && response.status() === 206);
    const pickPoint = driver.getByRole("button", { name: "Выбрать точку на карте" }).first();
    const latitude = driver.getByLabel("Широта 1", { exact: true });
    const longitude = driver.getByLabel("Долгота 1", { exact: true });
    const [originalLatitude, originalLongitude] = await Promise.all([latitude.inputValue(), longitude.inputValue()]);
    await pickPoint.click();
    const pointMap = driver.getByRole("region", { name: "Точка 1" });
    await tileRange;
    await expect(pointMap).toHaveAttribute("aria-busy", "false");
    await pointMap.locator("canvas").click({ position: { x: 90, y: 80 } });
    await expect(latitude).not.toHaveValue(originalLatitude);
    await latitude.fill(originalLatitude);
    await longitude.fill(originalLongitude);
    await driver.getByRole("button", { name: "Свернуть карту" }).click();

    await driver.getByRole("button", { name: "Рассчитать маршрут" }).click();
    await expect(driver.getByRole("status").filter({ hasText: "Маршрут и цена рассчитаны" })).toBeVisible();
    const routeMap = driver.getByRole("region", { name: "Карта маршрута" });
    await expect(routeMap).toHaveAttribute("aria-busy", "false");
    await expect(routeMap.locator("canvas")).toBeVisible();
    expect((await routeMap.locator(".map-canvas").boundingBox())?.height).toBeGreaterThan(200);
    await expect(driver.getByText("Подложка карты сейчас недоступна.", { exact: false })).toHaveCount(0);
    await capture(driver, "publish-preview");
    await capture(driver, "publish-viewport", { fullPage: false });
    await driver.getByRole("button", { name: "Опубликовать поездку" }).click();
    await expect(driver).toHaveURL(/\/trips\/\d+$/);
    await expect(driver.getByText("ГАЗ Соболь NN, синий", { exact: true })).toBeVisible();
    const trip = new URL(driver.url()).pathname.split("/").at(-1);
    await login(passenger, "passenger@example.test");
    await passenger.goto("/search");
    await place(passenger, "Откуда", "Каменск-Уральский");
    await place(passenger, "Куда", "Курган");
    await passenger.getByLabel("Дата поездки").fill(outbound.slice(0, 10));
    await passenger.getByRole("button", { name: "Найти поездку", exact: true }).click();
    const segmentCard = passenger.locator('a[href^="/trips/' + trip + '?"]');
    await expect(segmentCard).toBeVisible();
    await expect(passenger.getByRole("combobox", { name: "Откуда", exact: true })).toBeVisible();
    await capture(passenger, "segment-search", { fullPage: false });
    await segmentCard.click();
    await expect(passenger.getByRole("heading", { name: /Каменск-Уральский.*Курган/ })).toBeVisible();
    await expect(passenger.getByText("Главный вход, Каменск-Уральский", { exact: true })).toHaveCount(0);
    await passenger.getByRole("button", { name: "Отправить заявку" }).click();
    await expect(passenger).toHaveURL(/\/bookings\/\d+$/);
    await expect(passenger.locator(".status")).toHaveText("На рассмотрении");
    const bookingUrl = new URL(passenger.url()).pathname;
    await driver.goto(bookingUrl);
    await driver.getByRole("button", { name: "Подтвердить заявку" }).click();
    await expect(driver.locator(".status")).toHaveText("Подтверждена");
    await passenger.reload();
    await expect(passenger.getByText(/Главный вход, Каменск-Уральский/)).toBeVisible();
    await passenger.getByLabel("Сообщение", { exact: true }).fill("Подойду к главному входу.");
    await passenger.getByRole("button", { name: "Отправить сообщение" }).click();
    await expect(passenger.getByRole("log")).toContainText("Подойду к главному входу.");
    await capture(passenger, "confirmed-booking");
    await capture(passenger, "confirmed-viewport", { fullPage: false });

    // Imitate a hosted checkout in this browser only. The real booking remains a direct settlement.
    const bookingResponse = await passenger.request.get("/api/v1" + bookingUrl, { headers: { Accept: "application/json" } });
    expect(bookingResponse.ok()).toBe(true);
    const simulated = await bookingResponse.json() as Result<Booking>;
    const checkout = "https://yoomoney.ru/checkout/poputi-browser-test";
    const routePath = "**/api/v1" + bookingUrl;
    const payment = Object.assign(simulated.data.payment, { enabled: true, test: true, can_pay: true });
    await passenger.route(routePath, (route) => route.fulfill({ json: simulated }));
    await passenger.route(routePath + "/payment", async (route) => {
      expect(route.request().method()).toBe("POST");
      Object.assign(payment, { status: "pending", can_refresh: true, checkout_url: checkout });
      await route.fulfill({ json: simulated });
    });
    await passenger.route(checkout, (route) => route.fulfill({ status: 302, headers: { location: new URL(bookingUrl + "?payment=return", baseUrl).href } }));
    await passenger.route(routePath + "/payment/refresh", async (route) => {
      expect(route.request().method()).toBe("POST");
      Object.assign(payment, { status: "paid", can_pay: false, checkout_url: null });
      await route.fulfill({ json: simulated });
    });
    await passenger.reload();
    const paymentPanel = passenger.getByRole("region", { name: "Оплата поездки" });
    const pay = paymentPanel.getByRole("button", { name: "Оплатить через ЮKassa" });
    await expect(pay).toBeVisible();
    await capture(passenger, "payment-choice", { area: paymentPanel });
    await pay.click();
    await expect(passenger).toHaveURL(/\?payment=return$/);
    await expect(paymentPanel.getByRole("status")).toContainText("Оплата подтверждена");
    await capture(passenger, "payment-confirmed", { area: paymentPanel });
    await passenger.unrouteAll({ behavior: "wait" });
    await passenger.goto(bookingUrl);

    await writeFile(clock!, new Date(departure.getTime() + 60_000).toISOString());
    await driver.goto("/account?tab=trips");
    await driver.getByRole("button", { name: "Отметить выезд" }).click();
    await expect(driver.locator(".status")).toHaveText("В пути");
    await driver.goto(bookingUrl);
    await driver.getByRole("button", { name: "Отметить посадку" }).click();
    await expect(driver.locator(".status")).toHaveText("Посадка состоялась");
    await driver.getByRole("button", { name: "Отметить прибытие" }).click();
    await expect(driver.locator(".status")).toHaveText("Завершена");
    await driver.getByLabel("Отзыв", { exact: true }).fill("Пассажир пришёл вовремя.");
    await driver.getByRole("button", { name: "Опубликовать отзыв" }).click();
    await expect(driver.getByRole("heading", { name: "Оставить отзыв" })).toHaveCount(0);
    await passenger.reload();
    await passenger.getByLabel("Отзыв", { exact: true }).fill("Спасибо за поездку.");
    await passenger.getByRole("button", { name: "Опубликовать отзыв" }).click();
    await expect(passenger.getByRole("heading", { name: "Оставить отзыв" })).toHaveCount(0);
    await driver.goto("/account?tab=trips");
    await driver.getByRole("button", { name: "Завершить поездку" }).click();
    await expect(driver.locator(".status")).toHaveText("Завершена");
  } finally {
    await unlink(clock!).catch(() => undefined);
    await Promise.allSettled([driverContext.close(), passengerContext.close()]);
  }
});

test("administrator invites a moderator who activates the account and reviews a complaint", async ({ browser, request }, testInfo) => {
  test.skip(testInfo.project.name !== "chromium", "One stateful moderator test");
  const userContext = await browser.newContext({ baseURL: baseUrl });
  const desktopViewport = { width: 1440, height: 1000 };
  const adminContext = await browser.newContext({ baseURL: baseUrl, viewport: desktopViewport });
  const moderatorContext = await browser.newContext({ baseURL: baseUrl });
  const user = await userContext.newPage();
  const admin = await adminContext.newPage();
  const moderator = await moderatorContext.newPage();
  const report = "Проверка обращения " + Date.now();
  const invitedEmail = "moderation-" + Date.now() + "@example.test";
  const invitedPassword = "Invited-moderator-pass-2026!";
  try {
    await login(user, "passenger@example.test");
    await user.goto("/");
    await user.locator(".trip-card").first().click();
    await user.getByText("Пожаловаться", { exact: true }).last().click();
    await user.getByLabel("Что произошло?").fill(report);
    await user.getByRole("button", { name: "Отправить жалобу" }).click();
    await expect(user.getByRole("status")).toContainText("Обращение принято");

    await login(admin, "moderator@example.test");
    await admin.goto("/moderation");
    const team = admin.getByRole("region", { name: "Команда модерации" });
    await expect(team.getByRole("listitem").filter({ hasText: "moderator@example.test" })).toContainText("Администратор");
    await team.getByLabel("Имя модератора").fill("Приглашённый модератор");
    await team.getByLabel("Электронная почта модератора").fill(invitedEmail);
    await team.getByRole("button", { name: "Отправить приглашение" }).click();
    const member = team.getByRole("listitem").filter({ hasText: invitedEmail });
    await expect(member).toContainText("Ожидает подтверждения");
    await admin.setViewportSize({ width: 390, height: 844 });
    await expect.poll(() => admin.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await capture(admin, "moderation-admin-mobile");
    await admin.setViewportSize(desktopViewport);
    await capture(admin, "moderation-admin");
    await capture(admin, "moderation-team", { area: team });

    const firstLink = await messageLink(request, invitedEmail, "/auth/reset?");
    await member.getByRole("button", { name: /Отправить повторно/ }).click();
    await moderator.goto(await messageLink(request, invitedEmail, "/auth/reset?", firstLink));
    await moderator.getByLabel("Пароль", { exact: false }).first().fill(invitedPassword);
    await moderator.getByLabel("Повторите пароль").fill(invitedPassword);
    await moderator.getByRole("button", { name: "Сохранить пароль" }).click();
    await expect(moderator.getByRole("status")).toContainText("Пароль обновлён");
    await login(moderator, invitedEmail, invitedPassword);
    await expect(moderator.getByRole("link", { name: "Модерация" })).toBeVisible();
    await moderator.goto("/moderation");
    await expect(moderator.getByRole("heading", { name: "Обращения" })).toBeVisible({ timeout: 40_000 });
    await expect(moderator.getByRole("heading", { name: "Команда модерации" })).toHaveCount(0);
    const denied = await moderator.request.get("/api/v1/moderation/accounts", { headers: { Accept: "application/json" } });
    expect(denied.status()).toBe(403);
    const card = moderator.locator("article").filter({ hasText: report });
    await card.getByLabel("Причина").fill("Обращение проверено на учебных данных.");
    await card.getByRole("button", { name: "Сохранить решение" }).click();
    await expect(card.getByText("Решено", { exact: true })).toBeVisible();
    await admin.reload();
    await expect(member).toContainText("Активен");

    const reportsUrl = "/api/v1/moderation/reports?page=";
    const response = await moderator.request.get(reportsUrl + "1", { headers: { Accept: "application/json" } });
    expect(response.ok()).toBe(true);
    const firstPage = await response.json() as DataPage<Report>;
    const older = { ...firstPage.data[0], body: "Учебное обращение со второй страницы" };
    await moderator.route("**" + reportsUrl + "*", (route) => {
      const page = Number(new URL(route.request().url()).searchParams.get("page"));
      return route.fulfill({ json: {
        data: page === 2 ? [older] : firstPage.data,
        meta: { total: 32, last_page: 2, current_page: page },
      } });
    });
    await moderator.reload();
    const pages = moderator.getByRole("navigation", { name: "Страницы обращений" });
    await pages.getByRole("button", { name: "Дальше" }).click();
    await expect(pages).toContainText("2 из 2");
    await expect(moderator.getByText(older.body, { exact: true })).toBeVisible();
    await pages.getByRole("button", { name: "Назад" }).click();
    await expect(pages).toContainText("1 из 2");
  } finally {
    await Promise.allSettled([userContext.close(), adminContext.close(), moderatorContext.close()]);
  }
});
