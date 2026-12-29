<?php

namespace App\Modules\Marketing\Experience\Controllers;

use App\Modules\Marketing\Application\SeoDirectAuthority;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class SeoDirectControlController
{
    public function __invoke(Request $request, SeoDirectAuthority $authority): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Content-Type' => 'text/plain'];
        if ($request->getHost() !== 'erp.beyourlover.com' || $request->getQueryString() !== null || $request->getContent() !== '') {
            return response('', 403, $headers);
        }
        $projection = $authority->projection($request->bearerToken());

        return response($projection ?? '', $projection ? 200 : 403, $headers);
    }
}
