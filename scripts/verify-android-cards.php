<?php

declare(strict_types=1);

// Companion to verify-public-android.mjs. Use the same approved manifest.
// php scripts/verify-android-cards.php manifest.json < download.html
// Input is the public /download response. Never follow links from the page.
function verifyAndroidCards(string $html, array $manifest): void
{
    $labels = [
        'taxnest-pos.apk' => 'TaxNest PRA POS',
        'taxnest-fbr-pos.apk' => 'TaxNest FBR POS',
        'taxnest-di.apk' => 'TaxNest Digital Invoices',
        'taxnest-waiter.apk' => 'TaxNest Waiter',
        'taxnest-rider.apk' => 'TaxNest Rider',
        'taxnest-caller.apk' => 'TaxNest Caller',
        'taxnest-caller-plus.apk' => 'TaxNest Caller+',
    ];
    $versions = [];
    foreach ($manifest['artifacts'] ?? [] as $row) {
        $name = $row['name'] ?? '';
        $version = $row['version'] ?? '';
        if (!isset($labels[$name]) || isset($versions[$name]) || !is_string($version) || trim($version) === '') {
            throw new InvalidArgumentException('Unexpected, duplicate or unversioned APK');
        }
        $versions[$name] = $version;
    }
    if (count($versions) !== count($labels)) {
        throw new InvalidArgumentException('Expected seven APKs');
    }

    $doc = new DOMDocument();
    if (trim($html) === '' || !$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new RuntimeException('Missing download HTML');
    }
    $xpath = new DOMXPath($doc);
    $errors = [];
    // A page can be entirely legacy or pinned to one #676 generation.
    // Never accept a mixture, extra parameters or duplicate canonical links.
    $suffix = null;
    if (array_key_exists('batch', $manifest)) {
        if (!is_string($manifest['batch']) || !preg_match('/^[a-f0-9]{64}$/D', $manifest['batch'])) {
            throw new InvalidArgumentException('Invalid expected Android batch');
        }
        $suffix = '?batch='.$manifest['batch'];
    }
    foreach ($labels as $name => $label) {
        $url = 'https://taxnest.pk/downloads/'.$name;
        $links = $xpath->query("//a[starts-with(@href, '$url')]");
        if ($links->length !== 1) {
            $errors[] = "$name missing or duplicate canonical link";
            continue;
        }
        $actual = substr($links->item(0)->getAttribute('href'), strlen($url));
        if (($actual !== '' && !preg_match('/^\?batch=[a-f0-9]{64}$/D', $actual))
            || ($suffix !== null && $suffix !== $actual)) {
            $errors[] = "$name invalid or mixed download generation";
            continue;
        }
        $suffix = $actual;
        // The first six links have a wrapper. Caller+ is directly in its card.
        $card = $xpath->query('ancestor::div[h3 or h4][1]', $links->item(0))->item(0);
        if (!$card || $xpath->query('./h3 | ./h4', $card)->length !== 1) {
            $errors[] = "$name ambiguous card";
            continue;
        }
        if ($xpath->evaluate('normalize-space((./h3 | ./h4)[1])', $card) !== $label) {
            $errors[] = "$name wrong product name";
        }
        $line = $xpath->evaluate('normalize-space(./p[1])', $card);
        if (preg_match_all('/\bv([0-9][^\s]*)/i', $line, $matches) !== 1 || $matches[1][0] !== $versions[$name]) {
            $errors[] = "$name missing or mismatched version";
        }
    }
    if ($errors) {
        throw new RuntimeException(implode(PHP_EOL, $errors));
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc !== 2 || !is_file($argv[1])) {
        fwrite(STDERR, "Usage: php scripts/verify-android-cards.php manifest.json < download.html\n");
        exit(2);
    }
    verifyAndroidCards(stream_get_contents(STDIN), json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR));
    echo "Seven Android card names, versions and links match.\n";
}
