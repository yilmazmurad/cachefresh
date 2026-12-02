[English](README.md) | [Türkçe](README.tr.md)

# cachefresh

[![CI](https://github.com/yilmazmurad/cachefresh/actions/workflows/ci.yml/badge.svg)](https://github.com/yilmazmurad/cachefresh/actions/workflows/ci.yml)
![PHP](https://img.shields.io/badge/php-8.3%20%7C%208.4-777bb4)
![Lisans](https://img.shields.io/badge/lisans-MIT-green)

**PHP 8.3+ için sıfır bağımlılıklı RFC 9111 HTTP önbellekleme araç seti.** `Cache-Control`
başlığını ayrıştırır ve oluşturur, bir yanıtın *güncel yaşını* (current age) ve *tazelik ömrünü*
(freshness lifetime) RFC'de tanımlandığı şekliyle hesaplar, yanıtın saklanıp saklanamayacağına
karar verir ve yeni bir istek geldiğinde saklanan yanıtla ne yapılacağını söyler: taze olarak sun,
arka planda yenilerken bayat sun (RFC 5861), hata durumunda sun ya da önce doğrula.

Bu bir önbellek değildir. HTTP istemci önbelleği, ters proxy, API gateway veya CDN uyumlu bir
middleware yazarken herhangi bir depolamanın (PSR-6/PSR-16, Redis, APCu, dosya, veritabanı…)
önüne koyduğunuz **kural motorudur**. Düz dizilerle veya PSR-7 `getHeaders()` çıktısıyla çalışır;
saati parametre olarak aldığı için her karar deterministiktir ve kolayca test edilir.

## Özellikler

- `CacheControl` — RFC 9111 §5.2 için toleranslı ayrıştırıcı / katı serileştirici:
  virgül ve kaçış karakteri içeren quoted-string'ler, büyük/küçük harf duyarsız adlar, ilk
  tekrarın geçerli olması, delta-seconds doğrulaması ve 2^31'e kırpma, `private="…"` /
  `no-cache="…"` alan listeleri, bilinmeyen eklentilerin korunması, değişmez (immutable) akıcı
  builder (`withMaxAge()`, `withStaleWhileRevalidate()`, …).
- Tüm standart direktifler: `max-age`, `s-maxage`, `no-store`, `no-cache`, `private`, `public`,
  `must-revalidate`, `proxy-revalidate`, `must-understand`, `no-transform`, `only-if-cached`,
  `max-stale`, `min-fresh`, `immutable` (RFC 8246), `stale-while-revalidate`, `stale-if-error` (RFC 5861).
- `HttpDate` — RFC 9110 §5.6.7: IMF-fixdate, RFC 850 (iki haneli yıl kuralı) ve asctime
  ayrıştırıcısı ile biçimlendirici.
- `CacheEntry` — **RFC 9111 §4.2.3 yaş hesabı** (`apparent_age`, `response_delay`,
  `corrected_initial_age`, `resident_time`, `current_age`); eksik/geçersiz `Date` ve `Age`,
  saat kayması ve geri giden saatler güvenli şekilde ele alınır.
- `CachePolicy` (özel/private veya paylaşımlı/shared önbellek):
  - tazelik ömrü: `s-maxage` (yalnızca shared) → `max-age` → `Expires − Date` (`0` gibi geçersiz
    `Expires` = zaten süresi dolmuş) → `Date − Last-Modified` farkının %10'u kadar **sezgisel**
    (heuristic) ömür; oran ve üst sınır ayarlanabilir, yalnızca sezgisel önbelleklenebilir durum
    kodlarında veya `public` ile;
  - **saklanabilirlik** (§3): metot, durum kodu, `no-store` (istek ve yanıt), `must-understand`,
    shared önbellekte `private`, `Authorization` kuralı (§3.5), `Vary: *`;
  - `Decision` enum'u döndüren **değerlendirme** — `Fresh`, `StaleAllowed`,
    `StaleWhileRevalidate`, `Revalidate`; istekteki `no-cache`, `Pragma: no-cache`, `max-age`,
    `min-fresh`, `max-stale`, `stale-if-error` ile bayat içerik sunmayı yasaklayan direktifleri
    (`must-revalidate`, `proxy-revalidate`, `s-maxage`, `no-cache`) dikkate alır;
  - `ttl()`, `staleness()`, `canServeOnError()`, `ageHeader()` ve `retainFor` (kaydın daha ne
    kadar işe yarayacağı — depolama TTL'i olarak birebir) içeren `Evaluation`.
- Bağımlılık yok, global durum yok, `declare(strict_types=1)`, readonly sınıflar ve enum'lar,
  PHPStan max seviye, 79 PHPUnit testi.

## Kurulum

Paket Packagist'te yayınlanmıyor; VCS deposu tanımlayarak doğrudan GitHub'dan kurun:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/yilmazmurad/cachefresh" }
    ]
}
```

```bash
composer require yilmazmurad/cachefresh:^1.0
```

Ya da tek seferde:

```bash
composer config repositories.cachefresh vcs https://github.com/yilmazmurad/cachefresh
composer require yilmazmurad/cachefresh:^1.0
```

PHP 8.3 veya üzeri gerekir.

## Kullanım

### Cache-Control ayrıştırma ve oluşturma

```php
use Yilmazmurad\CacheFresh\CacheControl;

$cc = CacheControl::parse('public, max-age=3600, stale-while-revalidate=60, private="set-cookie"');
$cc->maxAge();                // 3600
$cc->staleWhileRevalidate();  // 60
$cc->privateFields();         // ['set-cookie']
$cc->noStore();               // false

$header = CacheControl::empty()
    ->withPublic()
    ->withMaxAge(60)
    ->withSMaxAge(600)
    ->withStaleIfError(86400)
    ->toString();             // "public, max-age=60, s-maxage=600, stale-if-error=86400"

CacheControl::fromArray(['no-cache' => ['set-cookie'], 'max-age' => 0])->toString();
// 'no-cache="set-cookie", max-age=0'
```

### Bu yanıtı saklamalı mıyım?

```php
use Yilmazmurad\CacheFresh\CachePolicy;

$policy = CachePolicy::sharedCache();   // veya CachePolicy::privateCache()

$policy->isStorable('GET', 200, $response->getHeaders(), $request->getHeaders());
```

### Yaş, tazelik ve sonraki istekte ne yapılacağı

```php
use Yilmazmurad\CacheFresh\CacheEntry;
use Yilmazmurad\CacheFresh\Decision;

// Zaman damgaları SİZİN saatinizden: isteğin gönderildiği ve yanıtın geldiği an.
$entry = new CacheEntry($status, $responseHeaders, $requestSentAt, $responseReceivedAt);

$evaluation = $policy->evaluate($entry, time(), $incomingRequestHeaders);

match ($evaluation->decision) {
    Decision::Fresh, Decision::StaleAllowed => $serve($entry, age: $evaluation->ageHeader()),
    Decision::StaleWhileRevalidate         => [$serve($entry), $refreshInBackground()],
    Decision::Revalidate                   => $sendConditionalRequest($entry), // If-None-Match / If-Modified-Since
};

// Kaynak sunucu çöktüğünde (5xx / ağ hatası):
if ($evaluation->canServeOnError()) {
    $serve($entry);
}

// Depolama TTL'i olarak (ör. PSR-16 $cache->set($key, $entry, $evaluation->retainFor)):
$evaluation->retainFor;
$evaluation->lifetime->seconds;  // ör. 3600
$evaluation->lifetime->source;   // LifetimeSource::MaxAge / SMaxAge / Expires / Heuristic / None
$evaluation->ttl();              // kalan tazelik süresi (bayatsa negatif)
```

### Sezgisel tazelik

```php
$policy = new CachePolicy(
    shared: false,
    heuristicFraction: 0.1,       // RFC 9111 §4.2.2 önerisi
    heuristicMaxLifetime: 86400,  // üst sınır (saniye)
    allowHeuristic: true,
);
```

### HTTP tarihleri

```php
use Yilmazmurad\CacheFresh\HttpDate;

HttpDate::parse('Sun, 06 Nov 1994 08:49:37 GMT');   // 784111777
HttpDate::parse('Sunday, 06-Nov-94 08:49:37 GMT');  // 784111777
HttpDate::parse('Sun Nov  6 08:49:37 1994');        // 784111777
HttpDate::format(784111777);                        // "Sun, 06 Nov 1994 08:49:37 GMT"
```

Çalıştırılabilir bir örnek: [`examples/demo.php`](examples/demo.php).

## Tasarım notları

- Bir direktif tekrarlanırsa ilk geçtiği değer kullanılır (RFC 9111 §4.2.1).
- Nitelikli `no-cache="alan"` yeniden doğrulamayı zorlamaz; `noCacheFields()` ile sunulur ki bu
  alanları çıkarabilesiniz. `private` direktifinin her biçimi, yanıtı shared önbellek için
  saklanamaz yapar.
- `Pragma: no-cache` yalnızca istekte `Cache-Control` yoksa dikkate alınır (§5.4).
- `206` ve `304` saklanabilir kabul edilmez: bunlar sizin önbelleğinize ait birleştirme mantığı ister.

## Geliştirme

```bash
composer install
composer test      # PHPUnit
composer analyse   # PHPStan, max seviye
composer lint      # php-cs-fixer (dry run); uygulamak için `composer fix`
composer ci        # hepsi birden
```

CI, GitHub Actions üzerinde PHP 8.3 ve 8.4 ile çalışır.

## Lisans

[MIT](LICENSE) © Murat Yılmaz
