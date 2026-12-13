# Эксплуатация и выпуск

## Подготовка Windows

Интерпретаторы соответствуют проектной матрице PHP 8.5–8.6, Node.js 24 и pnpm 11. В отдельную папку с ASCII-путём положите следующие компоненты. Если на C мало места, используйте диск с достаточным запасом.

| Относительный путь | Содержимое |
|---|---|
| `composer.phar` | Composer с [официального сайта](https://getcomposer.org/download/) |
| `pg/pgsql/bin` | [Переносимые бинарники PostgreSQL 18 для Windows](https://www.enterprisedb.com/download-postgresql-binaries) |
| `osrm/osrm/bin` и `osrm/osrm_bindings.libs` | Исполняемые файлы и DLL из [Windows wheel OSRM](https://pypi.org/project/osrm-bindings/) |
| `caddy/caddy.exe` | [Портативная сборка Caddy](https://github.com/caddyserver/caddy/releases) |
| `mailpit/mailpit.exe` | [Mailpit для Windows](https://github.com/axllent/mailpit/releases) |
| `geonames/RU.txt` | [GeoNames RU.zip](https://download.geonames.org/export/dump/RU.zip), лицензия CC BY 4.0 |
| `admin1CodesASCII.txt` | Справочник регионов [GeoNames](https://download.geonames.org/export/dump/admin1CodesASCII.txt) |
| `ural.osrm.*` либо `russia.osrm.*` | Файлы подготовленного графа OSRM |

В конфигурации PHP включите `openssl`, `curl`, `mbstring` и `pdo_pgsql`, при необходимости задайте путь к каталогу `ext`. Из `apps/api` выполните `php путь/к/composer.phar install`. В `apps/web` выполните `pnpm install --frozen-lockfile` и `pnpm build`. Затем запустите `scripts/start-local.ps1 -ProductionBuild` с параметром `-RuntimeDirectory`. На Windows путь к проекту с кириллицей можно представить ASCII-диском через `subst.exe` и передать его в `-ProjectDirectory`. На машине разработки для проекта использован диск `S:`.

## Геоданные

Для графа используйте [УФО](https://download.geofabrik.de/russia/ural-fed-district/index.html) или [Россию](https://download.geofabrik.de/russia/index.html). Порядок подготовки — `osrm-extract -p car.lua`, `osrm-partition`, `osrm-customize`. Служба запускается как `osrm-routed --algorithm mld`. Параметр `exclude=toll` исключает участки, помеченные в данных как платные. Пределы охвата определяются подключённым файлом.

Для карты используйте [PMTiles basemap](https://maps.protomaps.com/builds/) и [CLI PMTiles](https://github.com/protomaps/go-pmtiles/releases). Вызов `pmtiles extract` с регионом и предельным зумом сохраняет только нужные тайлы. Файл `infra/geodata/region.pmtiles` раздаётся по HTTP Range с сайта. На карте показывается атрибуция © OpenStreetMap contributors. При распространении графа и карты вместе с приложением сохраняйте сведения об источнике и соблюдайте ODbL. [Лицензия OpenStreetMap](https://www.openstreetmap.org/copyright)

Подложки подготовлены из сборки Protomaps от 6 декабря 2026 года. Региональный файл охватывает 58,6–66,1° в. д. и 54,2–58,4° с. ш. до зума 12. Архивы России `russia-overview.pmtiles` и `russia-detail.pmtiles` охватывают территорию за 180-м меридианом. Их максимальный зум составляет 9 и 11 соответственно. В Windows путь к архиву можно передать параметром `-MapFile`. Подробность подложки и охват маршрутизации задаются разными наборами. Каталог GeoNames импортируется отдельно и охватывает Россию.

Для подготовки графа на Windows предусмотрен `scripts/build-road-graph.ps1 -RuntimeDirectory <папка> -Coverage russia`. Поместите `russia.osm.pbf` в указанную папку. Для выпуска положите готовые `russia.osrm.*` и карту `region.pmtiles` в каталог `GEO_DATA_PATH` и задайте `ROUTER_GRAPH=russia`. По умолчанию каталогом геоданных служит `infra/geodata`. На нативном стенде команда `scripts/check-road-coverage.ps1 -Coverage russia` проверяет маршруты между областями и через границы часовых поясов.

Подготовку можно ускорить отбором дорожных объектов. Фильтр сохраняет узлы дорог, ссылки между объектами, паромные линии и ограничения поворотов. Для снимка Geofabrik от 10 декабря 2026 года размер исходной выгрузки составил 4,23 ГБ, дорожного файла — 778 МБ. Для этой сборки используйте `-Coverage russia-road-objects` и имя `russia-road-objects` в `ROUTER_GRAPH`. [Руководство Osmium](https://osmcode.org/osmium-tool/manual.html)

```powershell
osmium tags-filter russia.osm.pbf w/highway w/route w/bridge=movable 'r/type=restriction*' r/type=route r/type=connectivity r/type=destination_sign -o russia-road-objects.osm.pbf
```

Для межгородской сборки с меньшими требованиями к памяти отберите основные дороги, паромные линии и пути маршрутов общественного транспорта из дорожного файла. Подготовленный файл обрабатывается через `-Coverage russia-intercity` и запускается с `-GraphBase russia-intercity` на Windows либо с `ROUTER_GRAPH=russia-intercity` в Compose.

```powershell
$highways = 'w/highway=motorway,motorway_link,trunk,trunk_link,primary,primary_link,secondary,secondary_link,tertiary,tertiary_link,unclassified,road,ice_road,winter_road'
osmium tags-filter russia-road-objects.osm.pbf $highways 'w/route=ferry,shuttle_train' 'r/type=restriction*' 'r/route=bus,trolleybus,road,ferry,shuttle_train' 'r/type=destination_sign,connectivity' -o russia-intercity.osm.pbf
```

## Тестовый профиль

В Windows запустите сайт с `-Mode testing -Demo`. Он использует базу `poputi_e2e` и читает управляемое время только в окружении `testing` из файла тестовых часов. Бизнес-сценарий Playwright устанавливает время после выезда и убирает файл после теста. Для PHPUnit используйте отдельную базу `poputi_test`.

```powershell
# Из apps/api, с параметрами подключения к отдельной PostgreSQL
php vendor/phpunit/phpunit/phpunit --log-junit phpunit.xml
php vendor/bin/pint --test
php vendor/bin/phpstan analyse --memory-limit=512M

# Из apps/web
pnpm typecheck
pnpm lint
pnpm test
pnpm exec playwright install
pnpm test:e2e
pnpm build
```

Переменные PHPUnit для локального PostgreSQL — `DB_CONNECTION=pgsql`, `DB_HOST=127.0.0.1`, `DB_PORT=55432`, `DB_DATABASE=poputi_test`, `DB_USERNAME=poputi` и пароль из `pg-password`. Для сквозного теста передайте `E2E_CLOCK_FILE` с тем же абсолютным путём, что использует тестовый сервер. `PLAYWRIGHT_BROWSERS_PATH` указывает на папку скачанных браузеров. `E2E_CAPTURE_DIR` опционально сохраняет экраны.

Для нагрузочного испытания разверните отдельную копию учебной базы с именем `poputi_perf_*`. Примените `scripts/performance/fixture.sql` к этой базе. Запустите второй API с подключением к копии, укажите его адрес в `POPUTI_API`, адрес маршрутизатора в `POPUTI_OSRM`, идентификаторы остановок в `POPUTI_FROM_ID` и `POPUTI_TO_ID` и местную дату посадки в `POPUTI_SEARCH_DATE`. Вызов `k6 run scripts/performance/search-and-route.js` выполняет десятиминутный прогон и пишет JSON по пути из `POPUTI_SUMMARY`. Результат и пороги приведены в [отчёте испытаний](test-report.md).

На Windows скрипт `scripts/performance/run-windows.ps1` поднимает четыре независимых PHP-процесса и отдельный Caddy для испытания. Передайте `-RuntimeDirectory`, `-ProjectDirectory`, `-Database` с именем подготовленной копии и `-K6Path` с путём к k6. Службы основного сайта остаются в своём окружении.

## Подготовка публичного окружения

Настройте корневой `.env` для production, домен, HTTPS, ключ Laravel, пароль PostgreSQL и реальный SMTP. Слои `compose.yaml` и `compose.production.yaml` включают защищённые cookie на HTTPS. Первую запись цены топлива задаёт модератор.

```text
docker compose -f compose.yaml -f compose.production.yaml config --quiet
docker compose -f compose.yaml -f compose.production.yaml up -d --build
docker compose exec api php artisan migrate --force
docker compose exec api php artisan db:seed --force
docker compose exec api php artisan rides:import-places /maps/RU.txt --regions=/maps/admin1CodesASCII.txt
```

Для первого администратора зарегистрируйте аккаунт, подтвердите адрес и выполните `docker compose exec api php artisan rides:moderator admin@example.com --admin`, подставив его почту. Для назначения зарегистрированного модератора используется та же команда без `--admin`. Новых модераторов администратор может пригласить через сайт. Письма отправляет служба `queue`. Ссылка действует 60 минут по стандартной конфигурации сброса пароля. [Настройка сброса пароля в Laravel](https://laravel.com/php/docs/13.x/passwords)

Готовность базы проверяется на `/api/v1/health/ready`. Успешный ответ OSRM на маршрут с тремя точками и пробная доставка письма подтверждают готовность интеграций. История failed jobs проверяется через `php artisan queue:failed`. Планировщик запускает `rides:expire` каждую минуту. Обновляйте граф под версионным именем и переключайте конфигурацию после контрольных маршрутов.

До публичной регистрации подготовьте условия сервиса и политику персональных данных с реквизитами оператора. Размещение, уведомление и сроки хранения проверяются применительно к фактическому оператору и поставщикам. [152-ФЗ](https://www.consultant.ru/document/cons_doc_LAW_61801/)

## ЮKassa

Для онлайн-оплаты подключите магазин с продуктом «Безопасная сделка» и выплатами на кошелёк ЮMoney. Для пассажира действует цена брони. Доля платформы вычитается из выплаты, округляется вверх до копейки и должна учитывать комиссию ЮKassa по договору. Для сделки используется `fee_moment=deal_closed`, что позволяет вернуть всю сумму пассажиру. Согласуйте с ЮKassa схему чеков, тариф, срок сделки и оплату комиссий из баланса магазина. [Сценарий сделки](https://yookassa.ru/developers/solutions-for-platforms/safe-deal/integration/interaction-scenario), [выплаты](https://yookassa.ru/developers/solutions-for-platforms/safe-deal/integration/payouts), [возвраты](https://yookassa.ru/developers/solutions-for-platforms/safe-deal/integration/refunds)

### Настройка

Добавьте переменные в `apps/api/.env` для нативного запуска Windows или в корневой `.env` для Compose. `800` в примере означает 8 %, для магазина используйте долю по подключённому тарифу.

```dotenv
YOO_KASSA_ENABLED=true
YOO_KASSA_SHOP_ID=<идентификатор тестового магазина>
YOO_KASSA_SECRET_KEY=<секретный ключ тестового магазина>
YOO_KASSA_TEST=true
YOO_KASSA_PLATFORM_FEE_BPS=800
```

На Windows перезапустите службы по README. Для Compose обновите конфигурацию контейнеров `api`, `queue` и `schedule` и выполните миграции. Сохраните `APP_KEY` при смене релиза, он нужен для расшифровки сохранённых кошельков. Секрет магазина хранится на сервере.

В публичном кабинете ЮKassa укажите HTTPS-адрес `https://<ваш-домен>/api/v1/webhooks/yookassa` и события `payment.succeeded`, `payment.canceled`, `payout.succeeded`, `payout.canceled`, `refund.succeeded` и `deal.closed`. `APP_URL` должен указывать на этот же домен. В рабочем окружении укажите рабочие реквизиты, `APP_ENV=production` и `YOO_KASSA_TEST=false`. Тестовые и рабочие магазины используют отдельные базы. [Уведомления ЮKassa](https://yookassa.ru/developers/using-api/webhooks)

### Проверка магазина

1. Создайте тестовый магазин «Безопасная сделка». В кабинете водителя сохраните тестовый кошелёк ЮMoney из инструкции ЮKassa.
2. Подтвердите бронь, откройте её как пассажир и оплатите тестовой картой. После возврата нажмите «Проверить оплату», если статус ещё обновляется. На локальном HTTP-адресе статус сверяется через API и фоновой командой без публичного вебхука.
3. Доведите поездку до прибытия и завершите её. Сверьте успешную выплату в заявке и кабинете магазина. Для второй оплаченной брони отмените поездку до доставки и проверьте полный возврат.

Обычная установка оставляет онлайн-оплату выключенной до добавления реквизитов. Планировщик запускает обработку ожидающих платежей раз в минуту. Для отдельного запуска используйте `php artisan rides:payments-reconcile`. Если результат запроса неизвестен после окна безопасного повтора, сверяйте идентификаторы из `booking_payments` и `booking_payment_operations` в кабинете магазина перед финансовыми действиями. [Тестирование безопасной сделки](https://yookassa.ru/developers/solutions-for-platforms/safe-deal/testing), [правила повторных запросов](https://yookassa.ru/developers/using-api/interaction-format)

## Резервное копирование

Создавайте архив PostgreSQL в отдельном защищённом хранилище. Для небольшого развёртывания подходит `pg_dump -Fc`. Проверяйте восстановление `pg_restore --exit-on-error` на новой базе и сверяйте количество поездок и заявок. Сохраняйте версию исходников, ключи для расшифровки данных и ревизию географического набора в защищённом хранилище. Для возврата к предыдущему релизу выберите ранее собранные образы. Для несовместимых изменений БД восстановите проверенную копию.

## Иллюстрация на главной странице

Оригинальная иллюстрация `apps/web/public/images/ural-road.png` создана с помощью OpenAI ImageGen. Запрос описывал красный универсал на двухполосной дороге среди сосен и берёз в уральских холмах, мягкий вечерний свет, редакционный фотореализм и композицию с автомобилем в правой части кадра. Иллюстрация используется как оформление, координаты поездок получены из дорожных и картографических данных.
