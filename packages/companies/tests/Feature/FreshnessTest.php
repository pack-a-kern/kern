<?php

declare(strict_types=1);

use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Sources\DataGov\ResourceRef;

function publishedAt(string $modified): ResourceRef
{
    return new ResourceRef('ds', 'Dataset', 'res-1', 'https://data.gov.ro/f.xlsx', 'xlsx', $modified, 10, 'f.xlsx', 'F');
}

function lastRead(string $modified): SourceRun
{
    return (new SourceRun())->forceFill(['resource_id' => 'res-1', 'resource_modified_at' => $modified]);
}

it('takes a file as unchanged when the catalogue gives the stored instant to the microsecond', function (): void {
    // The catalogue's microseconds; the history keeps whole seconds.
    expect(Freshness::unchanged(publishedAt('2026-04-06T09:01:34.493522'), lastRead('2026-04-06 09:01:34')))->toBeTrue();
});

it('fetches a file re-issued a second later, or replaced by another resource', function (): void {
    expect(Freshness::unchanged(publishedAt('2026-04-06T09:01:35.000001'), lastRead('2026-04-06 09:01:34')))->toBeFalse()
        ->and(Freshness::unchanged(
            new ResourceRef('ds', 'Dataset', 'res-2', 'https://data.gov.ro/f.xlsx', 'xlsx', '2026-04-06T09:01:34', 10, 'f.xlsx', 'F'),
            lastRead('2026-04-06 09:01:34'),
        ))->toBeFalse();
});
