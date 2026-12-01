<?php

function slugMatches(string $slug): bool
{
    return preg_match(config('tenantbase.slug.pattern'), $slug) === 1;
}

it('accepts single DNS labels', function (string $slug): void {
    expect(slugMatches($slug))->toBeTrue();
})->with(['acme', 'acme-inc', 'a1b', '2024', 'acme--app', 'acme-x']);

it('refuses labels that are not valid hostnames', function (string $slug): void {
    expect(slugMatches($slug))->toBeFalse();
})->with([
    'trailing hyphen' => 'acme-',
    'leading hyphen' => '-acme',
    'encoded IDN look-alike' => 'xn--pple-43d',
    'reserved IDN shape' => 'ab--cd',
    'trailing newline' => "acme\n",
    'dot' => 'acme.inc',
    'uppercase' => 'Acme',
    'underscore' => 'acme_inc',
]);
