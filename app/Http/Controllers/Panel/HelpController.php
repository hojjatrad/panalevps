<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Panel\Guide;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه‌ی «آموزش پنل»: راهنمای همه‌ی بخش‌ها و تور آموزشی. */
final class HelpController extends Controller
{
    public function index(Request $request): Response
    {
        $admin = $request->user('admin');
        $sections = $admin instanceof \App\Models\Admin ? Guide::forAdmin($admin) : Guide::sections();
        $start = (string) $request->query('s', 'help');

        return Inertia::render('Help/Index', [
            'sections' => $sections,
            'start' => array_key_exists($start, $sections) ? $start : 'help',
        ]);
    }
}
