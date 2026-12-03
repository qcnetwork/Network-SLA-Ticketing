<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\View\View;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;

/**
 * The REST API guide for whoever connects another application, rendered from docs/webdocapi.md (what can be read and how to call it; server setup stays in docs/api.md) so the repo and the
 * page never disagree. Any signed-in user may open it at /webdocapi; nothing in the menu links to it.
 */
class ApiDocController extends Controller
{
    /** The production address written in the guide, swapped for the address this page is opened on. */
    private const DOC_HOST = 'https://ticketing.qcnetwork.net';

    public function __invoke(): View
    {
        $markdown = str_replace(self::DOC_HOST, rtrim(url('/'), '/'), File::get(base_path('docs/webdocapi.md')));

        return view('api-doc', [
            'html' => Str::markdown($markdown, [
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
                'heading_permalink' => ['id_prefix' => '', 'fragment_prefix' => '', 'symbol' => '#', 'insert' => 'after'],
            ], [new HeadingPermalinkExtension]),
        ]);
    }
}
