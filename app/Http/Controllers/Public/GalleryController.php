<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\PublicArtworkResource;
use App\Models\Artwork;
use App\Models\Gallery;
use App\Support\Seo\SeoBuilder;
use Illuminate\Http\Resources\Json\JsonResource;
use Inertia\Inertia;
use Inertia\Response;

class GalleryController extends Controller
{
    public function index(): Response
    {
        Inertia::share('seo', SeoBuilder::forArtIndex());

        return Inertia::render('Public/Galleries/Index', [
            // A resource collection gives the `meta.links` shape PublicPagination reads, like the artwork lists.
            'galleries' => JsonResource::collection(Gallery::published()
                ->withPublicCover()
                ->withCount(['artworks as published_artworks_count' => fn ($query) => $query->published()])
                ->orderBy('sort_order')
                ->paginate(6)
                ->withQueryString()),
            // Published artwork no published Gallery shows, so /art isn't limited to the Galleries.
            'otherArtworks' => PublicArtworkResource::collection(Artwork::published()
                ->without('media')
                // Matches Gallery::scopePublished().
                ->whereDoesntHaveRelation('galleries', 'publish_status', 'published')
                ->latest('created_on')
                ->paginate(6, pageName: 'artworks_page')
                ->withQueryString()),
        ]);
    }

    public function show(Gallery $gallery): Response
    {
        if ($gallery->publish_status !== 'published') {
            abort(404);
        }

        $gallery->load('coverArtwork.media');

        $artworks = $gallery->artworks()
            ->where('publish_status', 'published')
            ->without('media')
            ->orderBy('pivot_sort_order')
            ->paginate(6)
            ->withQueryString();

        Inertia::share('seo', SeoBuilder::forGallery($gallery));

        return Inertia::render('Public/Galleries/Show', [
            'gallery' => $gallery,
            'artworks' => PublicArtworkResource::collection($artworks),
        ]);
    }
}
