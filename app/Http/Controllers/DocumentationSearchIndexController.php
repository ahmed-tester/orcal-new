<?php

namespace App\Http\Controllers;

use App\Filament\Pages\SystemDocumentationPage;
use App\Services\Documentation\DocumentationSearchService;
use Illuminate\Http\JsonResponse;

class DocumentationSearchIndexController extends Controller
{
    public function __invoke(DocumentationSearchService $searchService): JsonResponse
    {
        abort_unless(SystemDocumentationPage::canAccess(), 403);

        $index = $searchService->getIndex(app()->getLocale());

        return response()
            ->json($index)
            ->header('Cache-Control', 'private, max-age=300');
    }
}
