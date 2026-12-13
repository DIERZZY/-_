"""Build the editable coursework report from project files and test results."""

import argparse
import json
from pathlib import Path
from xml.etree import ElementTree

from docx import Document
from docx.enum.style import WD_STYLE_TYPE
from docx.enum.table import WD_TABLE_ALIGNMENT
from docx.enum.text import WD_ALIGN_PARAGRAPH, WD_TAB_ALIGNMENT, WD_TAB_LEADER
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Cm, Pt, RGBColor


ROOT = Path(__file__).resolve().parents[1]
DOCS = ROOT / "docs"
SOURCES = [
    ("Росстандарт", "ГОСТ 7.32-2017. Система стандартов по информации, библиотечному и издательскому делу. Отчет о научно-исследовательской работе. Структура и правила оформления", "https://protect.gost.ru/gost/details/7d280e43-7036-4a69-8e6e-d15867028343"),
    ("Росстандарт", "ГОСТ Р 7.0.108-2022. Система стандартов по информации, библиотечному и издательскому делу. Библиографические ссылки на электронные документы, размещенные в информационно-телекоммуникационных сетях. Общие требования к составлению и оформлению", "https://protect.gost.ru/gost/details/df775619-cc9b-4cea-af6e-83e31a0aab9e"),
    ("BlaBlaCar", "Совместные поездки", "https://www.blablacar.ru/carpool"),
    ("Едем.рф", "Поиск попутчиков", "https://xn--d1abb2a.xn--p1ai/routes"),
    ("Laravel", "Laravel 13.x. Release Notes", "https://laravel.com/docs/13.x/releases"),
    ("Vercel", "Next.js. Self-Hosting", "https://nextjs.org/docs/app/guides/self-hosting"),
    ("PostgreSQL Global Development Group", "PostgreSQL 18. Explicit Locking", "https://www.postgresql.org/docs/18/explicit-locking.html"),
    ("Project OSRM", "OSRM API. Route Service", "https://project-osrm.org/docs/v5.24.0/api/#route-service"),
    ("OpenStreetMap Foundation", "Copyright and License", "https://www.openstreetmap.org/copyright"),
    ("ЮKassa", "Безопасная сделка. Сценарий взаимодействия", "https://yookassa.ru/developers/solutions-for-platforms/safe-deal/integration/interaction-scenario"),
    ("ЮKassa", "Безопасная сделка. Выплаты", "https://yookassa.ru/developers/solutions-for-platforms/safe-deal/integration/payouts"),
    ("ЮKassa", "Безопасная сделка. Возвраты", "https://yookassa.ru/developers/solutions-for-platforms/safe-deal/integration/refunds"),
    ("ЮKassa", "Входящие уведомления", "https://yookassa.ru/developers/using-api/webhooks"),
    ("ЮKassa", "Тестирование безопасной сделки", "https://yookassa.ru/developers/solutions-for-platforms/safe-deal/testing"),
    ("Microsoft", "Playwright. Installation", "https://playwright.dev/docs/intro"),
    ("W3C", "Web Content Accessibility Guidelines (WCAG) 2.2", "https://www.w3.org/TR/WCAG22/"),
]


def field(paragraph, instruction, initial_value):
    element = OxmlElement("w:fldSimple")
    element.set(qn("w:instr"), instruction)
    run = OxmlElement("w:r")
    text = OxmlElement("w:t")
    text.text = str(initial_value)
    run.append(text)
    element.append(run)
    paragraph._p.append(element)


def setup(document):
    section = document.sections[0]
    section.page_width = Cm(21)
    section.page_height = Cm(29.7)
    section.left_margin = Cm(3)
    section.right_margin = Cm(1.5)
    section.top_margin = Cm(2)
    section.bottom_margin = Cm(2)
    section.footer_distance = Cm(0.9)
    section.different_first_page_header_footer = True

    for style in document.styles:
        if style.type in (WD_STYLE_TYPE.PARAGRAPH, WD_STYLE_TYPE.CHARACTER):
            style.font.name = "Times New Roman"
            style.font.size = Pt(14)
            style.font.color.rgb = RGBColor.from_string("000000")
            fonts = style.element.get_or_add_rPr().find(qn("w:rFonts"))
            for name in ("asciiTheme", "hAnsiTheme", "eastAsiaTheme", "cstheme"):
                if fonts is not None:
                    fonts.attrib.pop(qn(f"w:{name}"), None)
    normal = document.styles["Normal"].paragraph_format
    normal.alignment = WD_ALIGN_PARAGRAPH.JUSTIFY
    normal.first_line_indent = Cm(1.25)
    normal.line_spacing = 1.5
    normal.space_before = Pt(0)
    normal.space_after = Pt(0)
    normal.widow_control = True

    for name in ("Title", "Heading 1", "Heading 2"):
        style = document.styles[name]
        style.font.bold = True
        style.font.italic = False
        layout = style.paragraph_format
        layout.first_line_indent = Cm(1.25)
        layout.alignment = WD_ALIGN_PARAGRAPH.LEFT
        layout.space_before = Pt(7 if name == "Heading 2" else 0)
        layout.space_after = Pt(7)
        layout.keep_with_next = True
        for border in style.element.xpath("./w:pPr/w:pBdr"):
            border.getparent().remove(border)
    for name in ("Caption", "Footer"):
        style = document.styles[name]
        style.font.italic = False
        style.font.bold = False
        style.font.size = Pt(12)
        style.paragraph_format.first_line_indent = Cm(0)
        style.paragraph_format.space_before = Pt(3)
        style.paragraph_format.space_after = Pt(0)
        style.paragraph_format.line_spacing = 1
    footer = section.footer.paragraphs[0]
    footer.alignment = WD_ALIGN_PARAGRAPH.CENTER
    field(footer, "PAGE", "2")

    refresh = OxmlElement("w:updateFields")
    refresh.set(qn("w:val"), "true")
    document.settings.element.append(refresh)
    document.core_properties.title = "Разработка веб-сервиса совместных поездок «По пути»"
    document.core_properties.subject = "Пояснительная записка к курсовой работе"
    document.core_properties.keywords = "PHP, Laravel, Next.js, PostgreSQL, OSRM, ЮKassa"
    document.core_properties.author = ""


def paragraphs(document, *items):
    for item in items:
        document.add_paragraph(item)


def table(document, caption_text, headings, rows, widths):
    caption = document.add_paragraph(caption_text, "Caption")
    caption.alignment = WD_ALIGN_PARAGRAPH.LEFT
    caption.paragraph_format.keep_with_next = True
    caption.paragraph_format.space_after = Pt(4)

    item = document.add_table(rows=1, cols=len(headings))
    item.style = "Table Grid"
    item.autofit = False
    item.alignment = WD_TABLE_ALIGNMENT.CENTER
    for column, width in zip(item.columns, widths):
        column.width = Cm(width)
    header = item.rows[0]
    header._tr.get_or_add_trPr().append(OxmlElement("w:tblHeader"))
    for index, values in enumerate([headings, *rows]):
        row = header if index == 0 else item.add_row()
        row._tr.get_or_add_trPr().append(OxmlElement("w:cantSplit"))
        for cell, value, width in zip(row.cells, values, widths):
            cell.width = Cm(width)
            paragraph = cell.paragraphs[0]
            paragraph.alignment = WD_ALIGN_PARAGRAPH.LEFT
            layout = paragraph.paragraph_format
            layout.first_line_indent = Cm(0)
            layout.line_spacing = 1.05
            layout.space_after = Pt(3)
            layout.space_before = Pt(3)
            layout.keep_with_next = index == 0
            run = paragraph.add_run(str(value))
            run.bold = index == 0
            run.font.size = Pt(12)


def bibliography_entry(document, index, organization, title, address):
    paragraph = document.add_paragraph(f"{index}. {title} // {organization} : сайт. — URL: ")
    paragraph.alignment = WD_ALIGN_PARAGRAPH.LEFT
    paragraph.paragraph_format.keep_together = True
    paragraph.paragraph_format.space_after = Pt(3)
    relationship = paragraph.part.relate_to(
        address,
        "http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink",
        is_external=True,
    )
    link = OxmlElement("w:hyperlink")
    link.set(qn("r:id"), relationship)
    run = OxmlElement("w:r")
    text = OxmlElement("w:t")
    text.text = address
    run.append(text)
    link.append(run)
    paragraph._p.append(link)
    paragraph.add_run(" (дата обращения: 12.12.2026). — Текст : электронный.")


def result_rows(runtime):
    rows = []
    php = runtime / "phpunit.xml"
    if php.is_file():
        root = ElementTree.parse(php).getroot()
        suites = root.findall("testsuite") if root.tag != "testsuite" else [root]
        if suites:
            total = sum(int(suite.get("tests", 0)) for suite in suites)
            failures = sum(int(suite.get(key, 0)) for suite in suites for key in ("errors", "failures", "skipped"))
            assertions = sum(int(suite.get("assertions", 0)) for suite in suites)
            rows.append(("PHPUnit и PostgreSQL", f"Успешно {total - failures} из {total}, утверждений — {assertions}"))
    browser = ROOT / "apps/web/test-results/browser-results.json"
    if browser.is_file():
        stats = json.loads(browser.read_text(encoding="utf-8-sig")).get("stats", {})
        rows.append(("Playwright", f"Успешно {stats.get('expected', '—')}, ошибок {stats.get('unexpected', '—')}, пропущено по настройкам профилей {stats.get('skipped', '—')}"))
    coverage = runtime / "road-coverage.json"
    if coverage.is_file():
        routes = json.loads(coverage.read_text(encoding="utf-8-sig"))
        passed = sum(route["passed"] for route in routes)
        rows.append(("Контрольные маршруты OSRM", f"Базовая проверка межгородского графа — {passed} из {len(routes)}"))
    load = runtime / "performance-results.json"
    if load.is_file():
        summary = json.loads(load.read_text(encoding="utf-8-sig"))
        if 600_000 <= summary["state"]["testRunDurationMs"] <= 640_000:
            metrics = summary["metrics"]
            search = metrics["http_req_duration{operation:search}"]["values"]["p(95)"]
            route = metrics["http_req_duration{operation:route}"]["values"]["p(95)"]
            latency = f"95-й процентиль поиска {search:.1f} мс, маршрута {route:.1f} мс".replace(".", ",")
            rows.append(("Базовый замер k6, 30 пользователей", latency))
    return rows


def centered(document, value, before=0, style=None):
    paragraph = document.add_paragraph(value, style)
    paragraph.alignment = WD_ALIGN_PARAGRAPH.CENTER
    paragraph.paragraph_format.first_line_indent = Cm(0)
    paragraph.paragraph_format.space_before = Pt(before)
    return paragraph


def cover(document):
    centered(document, "[Наименование образовательной организации]")
    centered(document, "[Подразделение / кафедра]", 9)
    centered(document, "ПОЯСНИТЕЛЬНАЯ ЗАПИСКА\nК КУРСОВОЙ РАБОТЕ", 148, "Title")
    theme = centered(document, "Разработка веб-сервиса совместных поездок «По пути»", 16)
    theme.runs[0].bold = True
    author = document.add_paragraph("Выполнила   [Фамилия И. О., группа]\nРуководитель   [Фамилия И. О.]")
    author.alignment = WD_ALIGN_PARAGRAPH.RIGHT
    author.paragraph_format.space_before = Pt(89)
    centered(document, "[Город]\n2026", 113)


def heading(document, title, level=1, structural=False, anchor=None):
    paragraph = document.add_heading(title, level)
    layout = paragraph.paragraph_format
    layout.page_break_before = level == 1
    if structural:
        paragraph.alignment = WD_ALIGN_PARAGRAPH.CENTER
        layout.first_line_indent = Cm(0)
    if anchor is not None:
        start = OxmlElement("w:bookmarkStart")
        start.set(qn("w:id"), str(anchor))
        start.set(qn("w:name"), f"course_{anchor}")
        paragraph._p.insert(1, start)
        end = OxmlElement("w:bookmarkEnd")
        end.set(qn("w:id"), str(anchor))
        paragraph._p.append(end)


def figure(document, path, caption):
    picture = centered(document, "", 8)
    picture.paragraph_format.keep_with_next = True
    shape = picture.add_run().add_picture(str(path), width=Cm(16.5))
    shape._inline.docPr.set("descr", "Форма с введённой маркой и моделью автомобиля, тремя остановками и расчётом маршрута на карте")
    if shape.height > Cm(18):
        shape.width = int(shape.width * Cm(18) / shape.height)
        shape.height = Cm(18)
    centered(document, caption, 5, "Caption")


def main(runtime, output, layout):
    document = Document()
    setup(document)
    screenshot = DOCS / "screenshots" / "publish-preview.png"
    has_figure = screenshot.is_file()
    rows = result_rows(runtime)
    figure_count = int(has_figure)
    table_count = 2 + int(bool(rows))
    positions = layout.get("headings", {})
    entries = []
    cover(document)

    def title(title_text, level=1, structural=False, contents_label=None):
        entries.append((title_text, level, contents_label or title_text))
        heading(document, title_text, level, structural, len(entries))

    heading(document, "РЕФЕРАТ", structural=True)
    stats = document.add_paragraph()
    stats.add_run("Пояснительная записка содержит ")
    field(stats, "NUMPAGES", layout.get("pages", 0))
    stats.add_run(f" с., {figure_count} рис., {table_count} табл., {len(SOURCES)} источников, {figure_count} прил.")
    keywords = document.add_paragraph(
        "СОВМЕСТНЫЕ ПОЕЗДКИ, БРОНИРОВАНИЕ, РАСЧЁТ СТОИМОСТИ, МАРШРУТИЗАЦИЯ, ЮKASSA, PHP, POSTGRESQL"
    )
    keywords.alignment = WD_ALIGN_PARAGRAPH.LEFT
    keywords.paragraph_format.space_before = Pt(10)
    keywords.paragraph_format.space_after = Pt(10)
    paragraphs(
        document,
        "Объект работы — организация совместных поездок по заранее запланированному маршруту. Цель работы — реализовать веб-сервис, в котором водитель предлагает свободные места, а пассажир выбирает участок и бронирует место по рассчитанной цене.",
        "Методы разработки включают моделирование состояний брони, транзакционную проверку вместимости, построение маршрута по дорожному графу и проверку интерфейса в браузерах. Серверная часть реализована на PHP с Laravel, пользовательская — на Next.js и React.",
        "Разработаны публикация и поиск поездок, промежуточная посадка, обмен сообщениями, сопровождение поездки и приём онлайн-оплаты через ЮKassa с выплатой водителю. Приложение запускается на локальном стенде. Платёжная логика проверяется с управляемыми ответами платёжного API.",
    )
    heading(document, "СОДЕРЖАНИЕ", structural=True)
    contents_position = len(document.paragraphs) - 1

    title("ВВЕДЕНИЕ", structural=True)
    paragraphs(
        document,
        "Свободные места в междугородних автомобилях можно бронировать на весь маршрут и на отдельные участки. При промежуточной посадке важно установить, в какой последовательности находятся остановки, сколько мест свободно на каждом отрезке и как изменяется сумма для пассажира. Ошибки в этих данных ведут к конфликтам между участниками.",
        "В работе поставлена цель разработать локально запускаемое приложение, в котором можно пройти путь от регистрации до окончания совместной поездки. Предмет работы — поиск по остановкам, расчёт стоимости, обработка заявки, контроль свободных мест и расчёты между участниками.",
    )
    for index, item in enumerate([
        "Изучить аналоги и определить требования к пользовательским сценариям.",
        "Спроектировать структуру приложения, базы данных и состояний бронирования.",
        "Реализовать публикацию маршрута и фиксированный расчёт по его отрезкам.",
        "Добавить расчёт напрямую и онлайн-оплату с автоматической выплатой.",
        "Проверить серверные сценарии, браузерный интерфейс и локальный запуск.",
    ], start=1):
        paragraph = document.add_paragraph(f"{index}) {item}")
        paragraph.paragraph_format.left_indent = Cm(1.75)
        paragraph.paragraph_format.first_line_indent = Cm(-0.5)
    paragraphs(document, "При оформлении записки использованы структура ГОСТ 7.32-2017 [1] и правила ссылок на электронные документы по ГОСТ Р 7.0.108-2022 [2].")

    title("1 Постановка задачи и анализ аналогов")
    paragraphs(
        document,
        "BlaBlaCar и Едем.рф предоставляют поиск попутчиков по направлению и дате. Водитель публикует предложение, пассажир выбирает подходящий вариант по времени, маршруту и цене [3, 4]. В учебном сервисе эти сценарии дополнены расчётом места на каждом отрезке и отображением состояний брони и платежа.",
        "Междугородняя поездка состоит из упорядоченных остановок. Водитель задаёт места встречи и количество свободных мест. Пассажир выбирает две остановки в порядке движения и получает цену за выбранный участок. После подтверждения место резервируется на каждом отрезке выбранного участка.",
        "Пользователь одного аккаунта может быть водителем в одной поездке и пассажиром в другой. Для подтверждённой заявки предусмотрены переписка, отмена, отметка посадки и высадки, отзыв и обращение к модератору. Цены хранятся и отображаются в рублях.",
        "При прямом расчёте пассажир передаёт сумму водителю. Онлайн-оплата доступна, когда подключены магазин ЮKassa и кошелёк водителя. При успешной доставке сервис инициирует выплату после окончания поездки. При отмене до доставки сервис запрашивает возврат.",
    )

    title("2 Архитектура и модель данных")
    title("2.1 Компоненты системы", level=2)
    paragraphs(
        document,
        "Браузер работает с одним адресом. Caddy направляет страницы в Next.js, а запросы к API — в Laravel. Сервер обращается к PostgreSQL, службе маршрутизации OSRM и платёжному API. Состав и назначение компонентов приведены в таблице 1.",
    )
    table(document, "Таблица 1 — Компоненты приложения", ("Компонент", "Технологии", "Назначение"), [
        ("Сервер", "PHP, Laravel 13", "HTTP API, сессии, валидация, фоновые задачи и миграции [5]."),
        ("Веб-интерфейс", "Next.js, React, TypeScript", "Адаптивные страницы, формы, сборка для самостоятельного размещения [6]."),
        ("Хранение", "PostgreSQL", "Транзакции, ограничения и блокировки строк [7]."),
        ("Маршруты и карта", "OSRM, MapLibre, PMTiles", "Дорожные расстояния и локальное отображение подложки на основе данных OpenStreetMap [8, 9]."),
    ], [3.25, 4.55, 8.7])
    title("2.2 Связи и права доступа", level=2)
    paragraphs(
        document,
        "Основные сущности — пользователь, автомобиль, поездка, остановка, отрезок и бронь. Бронь ссылается на две остановки и хранит зафиксированную цену. Платёжные таблицы содержат ссылки на бронь, сделку, оплату, выплату и возврат. История операций отделена от состояния заявки.",
        "Laravel проверяет входные данные и хранит сессии. Fortify обслуживает регистрацию и вход по паролю, Sanctum выдаёт CSRF-cookie. Пассажир получает точные места своего участка после подтверждения. Модератор рассматривает жалобы, а администратор приглашает сотрудников по одноразовой почтовой ссылке.",
    )

    title("3 Расчёт цены и бронирование")
    title("3.1 Цена места", level=2)
    paragraphs(
        document,
        "Расчёт использует дорожное расстояние, расход топлива и его цену. Длина в метрах умножается на расход в миллилитрах на 100 км и цену литра в копейках. Произведение делится на 100 000 000 и на число предложенных мест с учётом водителя. Результат округляется вниз до копейки.",
        "Например, при расходе 8 л/100 км, цене 65 рублей за литр и трёх предложенных местах доля за 100 км равна 130 рублям, за 200 км — 260 рублям. Бронь двух мест на обоих отрезках стоит 780 рублей. Целочисленная арифметика сохраняет одинаковую сумму в заявке и платёжном запросе.",
    )
    title("3.2 Транзакция подтверждения", level=2)
    paragraphs(
        document,
        "Бронь между остановками с номерами i и j занимает отрезки с i по j − 1. Два пассажира могут использовать одно и то же место на непересекающихся участках. Остаток по маршруту равен минимуму доступных мест среди его отрезков.",
        "При одновременном подтверждении двух заявок обе транзакции требуют блокировку строки одной поездки. Второй процесс перечитывает доступность после получения блокировки. Если мест уже недостаточно, он возвращает конфликт. Повторный запрос с тем же ключом возвращает уже созданную заявку.",
        "Класс Price рассчитывает цену, Inventory определяет доступность, BookingFlow управляет переходами заявки. TripSearch отбирает пары остановок в порядке движения и проверяет вместимость всех входящих отрезков на уровне SQL.",
    )

    title("4 Публикация и сопровождение поездки")
    paragraphs(
        document,
        "В разделе «Предложить поездку» водитель вписывает марку и модель автомобиля, указывает цвет, вместимость, топливо и расход. Эти поля доступны сразу при заполнении маршрута. Сервер проверяет значения и сохраняет автомобиль вместе с черновиком. При совпадении параметров повторно используется существующая запись.",
        "Водитель указывает города, время выезда и места встречи. Точки можно задать по координатам или выбрать на карте. После расчёта водитель видит геометрию маршрута, цену участков и может опубликовать поездку.",
    )
    if has_figure:
        paragraphs(document, "Форма с введённым автомобилем и рассчитанным маршрутом приведена на рисунке А.1.")
    paragraphs(
        document,
        "До планового выезда с первой остановки пассажир выбирает участок и отправляет заявку. После подтверждения доступны места встречи, фиксированная сумма и чат. Водитель отмечает выезд, посадку и прибытие. Когда пассажир доставлен, участники могут обменяться отзывами. Поездку завершают или прерывают с учётом состояния каждой брони.",
        "В форме автомобиля используются общие компоненты сайта и одинаковые серверные правила для кабинета и публикации. API сохраняет поддержку существующих записей об автомобилях и прежнего формата черновика с идентификатором.",
    )

    title("5 Онлайн-оплата и выплаты")
    title("5.1 Сценарий безопасной сделки", level=2)
    paragraphs(
        document,
        "При оплате подтверждённой брони сервер открывает безопасную сделку и передаёт ЮKassa фиксированную сумму. Пассажир вводит данные карты на странице провайдера [10]. После возвращения приложение запрашивает статус через API.",
        "Водитель привязывает именной или идентифицированный кошелёк ЮMoney и подтверждает его изменение паролем. Номер хранится в зашифрованном виде. Сумма выплаты равна цене брони за вычетом доли платформы, заданной в настройках магазина, и показывается водителю в заявке [11].",
        "Действия по результату поездки приведены в таблице 2. Учитывается, доставлен ли пассажир до своей остановки [10–12].",
    )
    table(document, "Таблица 2 — Действия с подтверждённой оплатой", ("Исход брони", "Следующая операция"), [
        ("Пассажир доставлен, поездка завершена или прервана после доставки", "Автоматическая выплата на кошелёк водителя."),
        ("Бронь отменена, пассажир не явился или поездка прервана до доставки", "Полный возврат пассажиру."),
        ("Результат операции неизвестен после истечения срока безопасного повтора", "Сверка с кабинетом ЮKassa."),
    ], [8, 8.5])
    title("5.2 Подтверждение и повторные запросы", level=2)
    paragraphs(
        document,
        "Уведомление служит поводом перечитать платёж или выплату в API магазина. Сервер сверяет идентификаторы, валюту, сумму и принадлежность операции. Фоновая команда обрабатывает ожидающие записи. При повторном сетевом запросе сохраняется его ключ [13].",
        "После отказа водитель может исправить кошелёк и снова запросить выплату. При неопределённом результате автоматический повтор за пределами допустимого окна прекращается, чтобы исключить повторное перечисление. Для проверки внешнего сервиса предусмотрен тестовый магазин [14].",
    )

    title("6 Испытания и эксплуатация")
    title("6.1 Проверка приложения", level=2)
    paragraphs(
        document,
        "Серверные тесты на PostgreSQL проверяют арифметику, доступ к данным, переходы брони, конкурентное подтверждение и ввод автомобиля. Платёжные тесты используют управляемые ответы на уровне HTTP-клиента. Проверены выплата после доставки, полный возврат, повтор после отказа и сверка уведомлений.",
        "Playwright проверяет публикацию и бронь на межгородском графе, возврат после имитации оплаты и активацию модератора по письму [15]. Проверены страницы обращений и доступность публичных страниц по WCAG [16]. Также прошли три теста Vitest, проверка типов, линтер и сборка Next.js.",
    )
    if rows:
        paragraphs(document, "Результаты приведены в таблице 3. Базовые замеры маршрутизации относятся к ранее подготовленному межгородскому графу.")
        table(document, "Таблица 3 — Результаты испытаний", ("Проверка", "Результат"), rows, [6, 10.5])
    title("6.2 Подготовка стенда к эксплуатации", level=2)
    paragraphs(
        document,
        "Локальный стенд включает PostgreSQL, OSRM, Laravel, Next.js, Caddy и Mailpit. Для сервера с оплатой устанавливаются HTTPS, секрет магазина, URL уведомлений и планировщик задач. Перед приёмом реальных платежей предусмотрена проверка с реквизитами тестового магазина ЮKassa. Команды запуска и конфигурация приведены в эксплуатационной документации.",
    )

    title("ЗАКЛЮЧЕНИЕ", structural=True)
    paragraphs(
        document,
        "Разработан веб-сервис совместных междугородних поездок с регистрацией, публикацией, поиском, бронированием участка, перепиской и отзывами. Разбиение маршрута на отрезки позволило рассчитывать фиксированную цену для пассажира и проверять наличие места при конкурентном подтверждении.",
        "Водитель может ввести марку и модель при публикации. Пассажир может рассчитаться напрямую или оплатить поездку через ЮKassa, если водитель подключил выплаты. Результат поездки определяет выпуск выплаты водителю или возврат пассажиру. Состояние операции показывается в заявке.",
        "Приложение сопровождается исходным кодом, инструкциями локального запуска, контрактом API и исполняемыми тестами. Подключение рабочего магазина и проверка его внешних операций выполняются средствами ЮKassa перед публикацией сервиса.",
    )
    title("СПИСОК ИСПОЛЬЗОВАННЫХ ИСТОЧНИКОВ", structural=True)
    for index, source in enumerate(SOURCES, start=1):
        bibliography_entry(document, index, *source)

    if has_figure:
        title("ПРИЛОЖЕНИЕ А", structural=True, contents_label="Приложение А Форма публикации поездки")
        centered(document, "Форма публикации поездки", 5, "Title")
        figure(document, screenshot, "Рисунок А.1 — Маршрут и сведения об автомобиле в форме публикации")

    contents = document.paragraphs[contents_position]._p
    for index, (heading_text, level, label) in enumerate(entries, start=1):
        paragraph = document.add_paragraph(label + "\t")
        paragraph.alignment = WD_ALIGN_PARAGRAPH.LEFT
        layout_format = paragraph.paragraph_format
        layout_format.first_line_indent = Cm(0)
        layout_format.left_indent = Cm(0 if level == 1 else 0.75)
        layout_format.tab_stops.add_tab_stop(Cm(16.5), WD_TAB_ALIGNMENT.RIGHT, WD_TAB_LEADER.DOTS)
        field(paragraph, f"PAGEREF course_{index} \\h", positions.get(heading_text, "—"))
        contents.addnext(paragraph._p)
        contents = paragraph._p
    document.save(output)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--runtime", type=Path, default=ROOT / ".runtime")
    parser.add_argument("--output", type=Path, default=DOCS / "coursework.docx")
    parser.add_argument("--layout", type=Path)
    options = parser.parse_args()
    known_pages = json.loads(options.layout.read_text(encoding="utf-8-sig")) if options.layout else {}
    main(options.runtime, options.output, known_pages)
