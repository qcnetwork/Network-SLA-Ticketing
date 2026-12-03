<x-layouts.app title="Dokumentasi API">
    {{-- Styles are scoped here so the page needs no asset rebuild. --}}
    <style>
        .api-doc { color: #334155; font-size: .9rem; line-height: 1.65; overflow-wrap: anywhere; }
        .api-doc h1 { font-size: 1.5rem; font-weight: 700; color: #0f172a; margin: 0 0 1rem; }
        .api-doc h2 { font-size: 1.2rem; font-weight: 700; color: #0f172a; margin: 2.25rem 0 .75rem; padding-top: 1rem; border-top: 1px solid #e2e8f0; }
        .api-doc h3 { font-size: 1rem; font-weight: 600; color: #1e293b; margin: 1.5rem 0 .5rem; }
        .api-doc h2, .api-doc h3 { scroll-margin-top: 5rem; }
        .api-doc p, .api-doc ul, .api-doc ol, .api-doc table, .api-doc pre, .api-doc blockquote { margin: 0 0 .9rem; }
        .api-doc ul { list-style: disc; padding-left: 1.25rem; }
        .api-doc ol { list-style: decimal; padding-left: 1.25rem; }
        .api-doc li { margin: .2rem 0; }
        .api-doc a { color: #4338ca; }
        .api-doc a:hover { text-decoration: underline; }
        .api-doc .heading-permalink { margin-left: .4rem; color: #cbd5e1; font-weight: 400; text-decoration: none; }
        .api-doc hr { display: none; }
        .api-doc code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: .82em; background: #f1f5f9; color: #9f1239; padding: .1rem .3rem; border-radius: .25rem; }
        .api-doc pre { background: #0f172a; color: #e2e8f0; padding: .9rem 1rem; border-radius: .5rem; overflow-x: auto; font-size: .8rem; line-height: 1.55; }
        .api-doc pre code { background: none; color: inherit; padding: 0; font-size: inherit; }
        .api-doc table { display: block; overflow-x: auto; border-collapse: collapse; font-size: .82rem; }
        .api-doc th, .api-doc td { border: 1px solid #e2e8f0; padding: .4rem .6rem; text-align: left; vertical-align: top; }
        .api-doc th { background: #f8fafc; font-weight: 600; color: #0f172a; }
        .api-doc blockquote { border-left: 4px solid #f59e0b; background: #fffbeb; color: #92400e; padding: .6rem .9rem; border-radius: .25rem; }
        .api-doc blockquote p { margin: 0; }
    </style>

    <article class="card api-doc mx-auto max-w-4xl p-5 sm:p-8">
        {!! $html !!}
    </article>
</x-layouts.app>
