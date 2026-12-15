<?php

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Symfony\Component\DomCrawler\Crawler;

Route::get('/saved-devices', function () {
    return response()->json(['data' => Cache::get('ifixdata.saved-devices', [])]);
});

Route::post('/saved-devices', function () {
    $device = request()->validate([
        'path' => ['required', 'string', 'regex:#^/Device/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$#'],
        'title' => ['required', 'string', 'max:200'],
        'image_url' => ['nullable', 'url', 'starts_with:https://guide-images.cdn.ifixit.com/'],
    ]);
    $device['source_url'] = 'https://www.ifixit.com'.$device['path'];
    $saved = Cache::get('ifixdata.saved-devices', []);
    $saved = array_values(array_filter($saved, fn (array $item) => $item['path'] !== $device['path']));
    array_unshift($saved, $device);
    Cache::forever('ifixdata.saved-devices', $saved);

    return response()->json($device, 201);
});

Route::delete('/saved-devices', function () {
    $path = (string) request()->query('path', '');
    if (! preg_match('#^/Device/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$#', $path) || str_contains($path, '..')) {
        return response()->json(['message' => 'Invalid saved device path.'], 422);
    }
    $saved = Cache::get('ifixdata.saved-devices', []);
    $saved = array_values(array_filter($saved, fn (array $item) => $item['path'] !== $path));
    Cache::forever('ifixdata.saved-devices', $saved);

    return response()->json(['data' => $saved]);
});

Route::get('/devices', function () {
    $requestedPath = (string) request()->query('path', '/Device/Phone');
    $urlPath = parse_url($requestedPath, PHP_URL_PATH);

    if (! is_string($urlPath)
        || $urlPath !== $requestedPath
        || ! preg_match('#^/Device/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$#', $urlPath)
        || str_contains($urlPath, '..')) {
        return response()->json(['message' => 'Invalid device page path.'], 422);
    }

    $sourceUrl = 'https://www.ifixit.com'.$urlPath;

    try {
        $page = Cache::remember('ifixit.dom-page.v6.'.sha1($urlPath), now()->addHours(6), function () use ($sourceUrl, $urlPath) {
            $response = Http::accept('text/html')
                ->withUserAgent('iFixData/1.0 (device catalog)')
                ->timeout(20)
                ->get($sourceUrl);
            $response->throw();

            $crawler = new Crawler($response->body(), $sourceUrl);
            $extractLinks = static function (Crawler $links): array {
                return array_values(array_filter($links->each(function (Crawler $link) {
                    $href = (string) $link->attr('href');
                    $title = trim(preg_replace('/\\s+/u', ' ', $link->text('')));
                    if ($title === '' || ! str_starts_with($href, '/')) {
                        return null;
                    }

                    return [
                        'title' => html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                        'path' => parse_url($href, PHP_URL_PATH),
                        'source_url' => 'https://www.ifixit.com'.$href,
                    ];
                })));
            };

            $items = $crawler->filter('a.categoryAnchor[href^="/Device/"]')->each(function (Crawler $link) {
                $href = (string) $link->attr('href');
                $title = $link->filter('h5.title')->count()
                    ? trim($link->filter('h5.title')->text())
                    : trim($link->text());

                if ($title === '' || ! str_starts_with($href, '/Device/')) {
                    return null;
                }

                return [
                    'title' => html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'path' => $href,
                    'image_url' => $link->filter('img')->count() ? trim((string) ($link->filter('img')->first()->attr('src') ?: $link->filter('img')->first()->attr('data-src'))) : null,
                ];
            });
            $items = array_values(array_filter($items));

            $modelHeading = $crawler->filterXPath('//h2[normalize-space(.)="Models"]')->first();
            $modelBlock = $modelHeading->count()
                ? $modelHeading->ancestors()->filter('div.js-dynamic-toc-section')->first()
                : new Crawler();
            $modelNumbers = $modelBlock->count()
                ? trim(preg_replace('/^Models\\s*/u', '', preg_replace('/\\s+/u', ' ', $modelBlock->text(''))))
                : '';

            $title = $crawler->filter('h1')->count()
                ? trim($crawler->filter('h1')->first()->text())
                : basename($urlPath);
            return [
                'title' => html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                'source_url' => $sourceUrl,
                'is_leaf' => count($items) === 0,
                'data' => $items,
                'content' => [
                    'guides' => count($items) === 0
                        ? $extractLinks($crawler->filter('a[href^="/Guide/"]'))
                        : [],
                    'model_numbers' => $modelNumbers,
                ],
            ];
        });
    } catch (RequestException $exception) {
        if ($exception->response->status() === 404) {
            return response()->json(['message' => 'Device page not found.'], 404);
        }

        report($exception);

        return response()->json(['message' => 'iFixit is temporarily unavailable.'], 503);
    } catch (\Throwable $exception) {
        report($exception);

        return response()->json(['message' => 'Unable to read the iFixit device page.'], 502);
    }

    return response()->json([
        'path' => $urlPath,
        ...$page,
    ])->header('Cache-Control', 'public, max-age=300');
});

Route::get('/guides', function () {
    $requestedPath = (string) request()->query('path', '');
    $urlPath = parse_url($requestedPath, PHP_URL_PATH);

    if (! is_string($urlPath)
        || $urlPath !== $requestedPath
        || ! preg_match('#^/Guide/[A-Za-z0-9+%_.-]+/[0-9]+$#', $urlPath)
        || str_contains($urlPath, '..')) {
        return response()->json(['message' => 'Invalid repair guide path.'], 422);
    }

    $sourceUrl = 'https://www.ifixit.com'.$urlPath;

    if (request()->boolean('summary')) {
        try {
            $summary = Cache::remember('ifixit.dom-guide-summary.v1.'.sha1($urlPath), now()->addHours(6), function () use ($sourceUrl) {
                $response = Http::accept('text/html')
                    ->withUserAgent('iFixData/1.0 (repair guide reader)')
                    ->timeout(25)
                    ->get($sourceUrl);
                $response->throw();
                $crawler = new Crawler($response->body(), $sourceUrl);

                return [
                    'title' => $crawler->filter('h1')->count() ? trim($crawler->filter('h1')->first()->text()) : '',
                    'steps_count' => $crawler->filter('li.step-wrapper.js-step')->count(),
                    'source_url' => $sourceUrl,
                ];
            });
        } catch (RequestException $exception) {
            report($exception);

            return response()->json(['message' => 'iFixit is temporarily unavailable.'], 503);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Unable to read this repair guide.'], 502);
        }

        return response()->json(['path' => $urlPath, ...$summary])->header('Cache-Control', 'public, max-age=300');
    }

    try {
        $guide = Cache::remember('ifixit.dom-guide.v3.'.sha1($urlPath), now()->addHours(6), function () use ($sourceUrl, $urlPath) {
            $response = Http::accept('text/html')
                ->withUserAgent('iFixData/1.0 (repair guide reader)')
                ->timeout(25)
                ->get($sourceUrl);
            $response->throw();

            $crawler = new Crawler($response->body(), $sourceUrl);
            $steps = $crawler->filter('li.step-wrapper.js-step')->each(static function (Crawler $step, int $index) {
                $title = $step->filter('.stepTitleTitle')->count()
                    ? trim(preg_replace('/\\s+/u', ' ', $step->filter('.stepTitleTitle')->text('')))
                    : '';
                $instructions = array_values(array_filter($step->filter('.step-content p')->each(static function (Crawler $paragraph) {
                    $text = trim(preg_replace('/\\s+/u', ' ', $paragraph->text('')));

                    return $text === '' ? null : html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                })));
                $images = array_values(array_filter($step->filter('img.stepImage.js-step-main-image')->each(static function (Crawler $image) {
                    if (str_contains((string) $image->attr('class'), 'js-step-thumbnail')) {
                        return null;
                    }

                    $src = (string) ($image->attr('src') ?: $image->attr('data-src'));
                    if ($src === '') {
                        return null;
                    }

                    return [
                        'url' => str_starts_with($src, '//') ? 'https:'.$src : $src,
                        'alt' => trim((string) $image->attr('alt')),
                    ];
                })));

                return [
                    'number' => (int) ($step->attr('data-step-number') ?: $index + 1),
                    'title' => html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'instructions' => $instructions,
                    'images' => $images,
                ];
            });
            $intro = $crawler->filter('.introduction-container p')->each(static function (Crawler $paragraph) {
                $text = trim(preg_replace('/\\s+/u', ' ', $paragraph->text('')));

                return $text === '' ? null : html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            });
            $intro = array_values(array_filter($intro));
            $tools = $crawler->filter('li[itemprop="tool"]')->each(static function (Crawler $tool) {
                $name = $tool->filter('meta[itemprop="name"]')->count()
                    ? trim((string) $tool->filter('meta[itemprop="name"]')->first()->attr('content'))
                    : '';
                if ($name === '') {
                    return null;
                }

                $image = $tool->filter('img')->count() ? trim((string) $tool->filter('img')->first()->attr('src')) : '';
                $url = $tool->filter('meta[itemprop="url"]')->count()
                    ? trim((string) $tool->filter('meta[itemprop="url"]')->first()->attr('content'))
                    : '';

                return [
                    'title' => html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                    'image_url' => $image === '' ? null : (str_starts_with($image, '//') ? 'https:'.$image : $image),
                    'source_url' => $url,
                ];
            });

            return [
                'title' => $crawler->filter('h1')->count() ? trim($crawler->filter('h1')->first()->text()) : basename($urlPath),
                'source_url' => $sourceUrl,
                'introduction' => $intro,
                'tools' => array_values(array_filter($tools)),
                'steps' => $steps,
            ];
        });
    } catch (RequestException $exception) {
        if ($exception->response->status() === 404) {
            return response()->json(['message' => 'Repair guide not found.'], 404);
        }

        report($exception);

        return response()->json(['message' => 'iFixit is temporarily unavailable.'], 503);
    } catch (\Throwable $exception) {
        report($exception);

        return response()->json(['message' => 'Unable to read the iFixit repair guide.'], 502);
    }

    return response()->json([
        'path' => $urlPath,
        ...$guide,
    ])->header('Cache-Control', 'public, max-age=300');
});
