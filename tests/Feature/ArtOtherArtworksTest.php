<?php

use App\Models\Artwork;
use App\Models\Gallery;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

// #61: /art lists, under the Gallery cards, the published Artwork that isn't in
// any published Gallery, paginated on its own `artworks_page`.

beforeEach(function () {
    Storage::fake('media_private');
    Storage::fake('public');
    Storage::fake('r2_private');
    Storage::fake('r2_public');
});

function otherArtwork(array $attributes = []): Artwork
{
    $artwork = Artwork::factory()->create(array_merge([
        'publish_status' => 'published',
        'nsfw_flag' => false,
    ], $attributes));
    $artwork->addMedia(UploadedFile::fake()->image('art.jpg', 400, 600))->toMediaCollection('artwork');

    return $artwork->fresh();
}

function otherGallery(string $status, Artwork ...$artworks): Gallery
{
    $gallery = Gallery::factory()->create(['publish_status' => $status]);
    $gallery->artworks()->attach(collect($artworks)->pluck('id')->all());

    return $gallery;
}

/** @return array<string, mixed> */
function otherProps(TestResponse $response): array
{
    $props = $response->assertOk()->viewData('page')['props'];

    return json_decode((string) json_encode($props), true);
}

/** @return array<string, mixed> the listed artwork with the given id */
function otherFind(array $props, int $id): array
{
    $found = collect($props['otherArtworks']['data'])->firstWhere('id', $id);

    expect($found)->not->toBeNull("Artwork {$id} not listed");

    return $found;
}

/** @return list<int> */
function otherIds(array $props): array
{
    return collect($props['otherArtworks']['data'])->pluck('id')->all();
}

test('lists artwork in no gallery or only in draft galleries, but not artwork in a published gallery', function () {
    $loose = otherArtwork(['created_on' => now()->subDays(1)]);
    $draftOnly = otherArtwork(['created_on' => now()->subDays(2)]);
    $galleried = otherArtwork(['created_on' => now()->subDays(3)]);
    $both = otherArtwork(['created_on' => now()->subDays(4)]);

    otherGallery('draft', $draftOnly, $both);
    otherGallery('published', $galleried, $both);

    $props = otherProps($this->get(route('art.index')));

    expect(otherIds($props))->toBe([$loose->id, $draftOnly->id]);
});

test('never lists unpublished artwork', function () {
    otherArtwork(['publish_status' => 'draft']);
    $published = otherArtwork();

    expect(otherIds(otherProps($this->get(route('art.index')))))->toBe([$published->id]);
});

test('is empty when every published artwork is in a published gallery', function () {
    otherGallery('published', otherArtwork(), otherArtwork());

    expect(otherProps($this->get(route('art.index')))['otherArtworks']['data'])->toBe([]);
});

test('flagged artwork carries no media urls before consent and its own after reveal', function () {
    $flagged = otherArtwork(['nsfw_flag' => true]);

    $props = otherProps($this->get(route('art.index')));
    expect(otherFind($props, $flagged->id)['media_withheld'])->toBeTrue();
    assertNoMediaUrlsFor($props, $flagged);

    $this->post(route('mature-consent.store'), ['artwork_id' => $flagged->id]);

    $after = otherFind(otherProps($this->get(route('art.index'))), $flagged->id);
    expect($after['media_withheld'])->toBeFalse()
        ->and($after['media_urls'])->not->toBeEmpty();
});

test('props never expose an original', function () {
    $artwork = otherArtwork();
    $originalUrl = $artwork->getFirstMedia('artwork')->getUrl();

    $props = otherProps($this->get(route('art.index')));

    expect($props['otherArtworks']['data'])->toHaveCount(1);
    assertNoOriginalMedia($props['otherArtworks'], [$originalUrl]);
});

test('the artwork list paginates six per page on artworks_page, newest first', function () {
    $artworks = collect(range(1, 8))
        ->map(fn ($i) => otherArtwork(['created_on' => now()->subDays($i)]));

    $first = otherProps($this->get(route('art.index')));
    $second = otherProps($this->get(route('art.index', ['artworks_page' => 2])));

    expect(otherIds($first))->toBe($artworks->take(6)->pluck('id')->all())
        ->and(otherIds($second))->toBe($artworks->slice(6)->pluck('id')->values()->all())
        ->and($second['otherArtworks']['meta']['current_page'])->toBe(2);
});

test('the gallery and artwork paginators keep each other\'s page in their links', function () {
    foreach (range(1, 7) as $i) {
        Gallery::factory()->create(['publish_status' => 'published', 'sort_order' => $i]);
    }
    foreach (range(1, 7) as $i) {
        otherArtwork(['created_on' => now()->subDays($i)]);
    }

    $props = otherProps($this->get(route('art.index', ['page' => 2, 'artworks_page' => 2])));

    expect($props['galleries']['meta']['current_page'])->toBe(2)
        ->and($props['galleries']['data'])->toHaveCount(1)
        ->and($props['otherArtworks']['meta']['current_page'])->toBe(2)
        ->and($props['otherArtworks']['data'])->toHaveCount(1);

    $galleryLinks = collect($props['galleries']['meta']['links'])->pluck('url')->filter();
    $artworkLinks = collect($props['otherArtworks']['meta']['links'])->pluck('url')->filter();

    expect($galleryLinks)->not->toBeEmpty()
        ->and($artworkLinks)->not->toBeEmpty();
    $galleryLinks->each(fn ($url) => expect($url)->toContain('artworks_page=2'));
    $artworkLinks->each(fn ($url) => expect($url)->toMatch('/[?&]page=2(&|$)/'));
});

test('gallery cards still render on a later artworks_page', function () {
    Gallery::factory()->create(['publish_status' => 'published']);
    foreach (range(1, 7) as $i) {
        otherArtwork(['created_on' => now()->subDays($i)]);
    }

    $props = otherProps($this->get(route('art.index', ['artworks_page' => 2])));

    expect($props['galleries']['data'])->toHaveCount(1);
});
