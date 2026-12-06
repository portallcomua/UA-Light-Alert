# UA Light Alert 4.9.3

WordPress plugin and Android companion app for electricity outage schedules, advance alerts, UA Project Manager ad blocks (`uapm-ad-blocks`), and UA Pay Box monetization (`uapm-paybox-services`).

## Existing functionality preserved

- Shortcode: `[ua_light_schedule]` (and `[grafik_svitla]`)
- Region and group selection with local-device selection memory
- Outage schedule table and next-change countdown
- Advertising managed centrally via UA Project Manager (`uapm-ad-blocks`)
- Android Pro monetization & billing managed centrally via UA Pay Box (`uapm-paybox-services`)
- Customizable OpenGraph / social share metadata

## Configurable advance alerts

In **Графік світла → Налаштування сповіщень**:

- Select an alert lead time of 1, 5, or 10 minutes; the timer triggers at the selected threshold, not at a rounded-up minute.
- Set a separate MP3 or live microphone recording for the upcoming outage and for power restoration.
- Configure Ukrainian TTS speech mode or custom MP3 playback and preview sounds directly in admin.

## PWA & Android App install

- Primary action button: **Встановити додаток** (APK release URL or Google Play URL).
- Secondary button: **Дивитись на сайті без встановлення додатка** (web / PWA schedule view).

## Background push notifications

Server-side Web Push subscriptions and minute-based schedule checks keep alerts working reliably, while the native Android app supports AlarmManager exact alarms and WorkManager background sync.

## Requirements

- WordPress with PHP 7.4 or newer
- HTTPS is required for service workers, notifications, and PWA installation (except localhost)
- A site icon configured in WordPress is recommended for the installed app icon

## Validation

The repository workflow checks PHP syntax and the service-worker JavaScript syntax on pushes and pull requests.


## Оновлення через GitHub Releases

Плагін перевіряє останній опублікований GitHub Release репозиторію
`portallcomua/UA-Light-Alert` і показує стандартне оновлення WordPress на сторінці
**Плагіни** та в **Консоль → Оновлення**. Перевірка кешується на 6 годин.

Після зміни номера `Version` у заголовку `ua-light-alert.php` та злиття змін у `main`
workflow `.github/workflows/release.yml` автоматично створює опублікований реліз
`vX.Y.Z` і прикріплює інсталяційний ZIP `ua-light-alert-X.Y.Z.zip`.
Updater завантажує саме цей інсталяційний ZIP і зберігає назву чинного каталогу
плагіна, зокрема `wp-content/plugins/ua-light-alert`, щоб оновлення відбувалося поверх
наявної інсталяції.

**Перший перехід:** версії 4.1.0 не мають GitHub-updater. Якщо на сайті ще встановлена
4.1.0, перший перехід на версію з updater потрібно виконати вручну через інсталяційний ZIP.
Після цього наступні опубліковані релізи з'являтимуться як звичайні оновлення в адмінці.
