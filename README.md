# iFixData Laravel Backend

Laravel backend for the iFixData React Native app. It downloads iFixit device pages as HTML, extracts device links with Symfony DomCrawler and CSS Selector, then caches parsed pages for six hours.

## Run locally

Requirements: PHP 8.3+ and Composer.

```powershell
composer install
if (!(Test-Path .env)) { Copy-Item .env.example .env }
php artisan key:generate
php artisan serve --host 0.0.0.0 --port 8000
```

## Endpoint

- `GET /api/devices` — children from iFixit's Phone page.
- `GET /api/devices?path=%2FDevice%2FiPhone` — iPhone models.
- `GET /api/devices?path=%2FDevice%2FAndroid_Phone` — Android phone models/categories.

The parser reads links matching `a.categoryAnchor[href^="/Device/"]` from the requested iFixit page. If iFixit changes its page markup, update the selector in `routes/api.php`.
