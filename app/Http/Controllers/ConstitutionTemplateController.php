<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Serve the editable commissioner template independently of league membership. */
class ConstitutionTemplateController extends Controller
{
    /** Download only the fixed repository-owned Word file; browser input cannot select a path. */
    public function __invoke(): BinaryFileResponse
    {
        $path = base_path('docs/commissioner/dynasty-league-constitution-template.docx');
        abort_unless(is_file($path), 404);

        return response()->download($path, 'DynastyIQ-Dynasty-League-Constitution.docx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
