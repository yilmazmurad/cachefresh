<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Yilmazmurad\CacheFresh\CacheControl;
use Yilmazmurad\CacheFresh\CacheEntry;
use Yilmazmurad\CacheFresh\CachePolicy;
use Yilmazmurad\CacheFresh\HttpDate;

$now = time();
$policy = CachePolicy::sharedCache();

$headers = [
    'Date' => HttpDate::format($now),
    'Cache-Control' => (string) CacheControl::empty()->withPublic()->withMaxAge(60)->withStaleWhileRevalidate(30)->withStaleIfError(300),
];

printf("Cache-Control: %s\n", $headers['Cache-Control']);
printf("storable: %s\n", $policy->isStorable('GET', 200, $headers) ? 'yes' : 'no');

$entry = CacheEntry::receivedAt(200, $headers, $now);
foreach ([10, 75, 120, 400] as $offset) {
    $e = $policy->evaluate($entry, $now + $offset);
    printf(
        "t+%-3d age=%-3d ttl=%-4d decision=%-22s serve-on-error=%s retain=%d\n",
        $offset,
        $e->currentAge,
        $e->ttl(),
        $e->decision->value,
        $e->canServeOnError() ? 'yes' : 'no',
        $e->retainFor,
    );
}
