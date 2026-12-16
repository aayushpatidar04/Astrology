<?php

namespace App\Http\Controllers;

use App\Models\Astrologer;
use App\Models\Blog;
use App\Models\BlogCategory;
use App\Models\Horoscope;
use App\Models\User;
use App\Services\AstroAiService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class MainController extends Controller
{
    public function index()
    {
        return Inertia::render('HomePage/Index', [
            'user' => Auth::user()?->load('wallet'),
            'blogs' => Blog::latest()->take(3)->get(),
            'astrologers' => Astrologer::human()->with('user')->where('online', 1)->latest()->take(9)->get()
        ]);
    }

    public function about()
    {
        return Inertia::render('AboutUs/Index', [
            'user' => Auth::user()?->load('wallet'),
        ]);
    }

    public function services()
    {
        return Inertia::render('Services/Index', [
            'user' => Auth::user()?->load('wallet'),
        ]);
    }

    public function blog()
    {
        return Inertia::render('Blog/Index', [
            'user' => Auth::user()?->load('wallet'),
            'blogs' => Blog::latest()->paginate(20),
            'categories' => BlogCategory::all()
        ]);
    }

    public function categoryBlogs($slug)
    {
        $category = BlogCategory::where('slug', $slug)->first();

        if ($category) {
            return Inertia::render('Blog/Index', [
                'user' => Auth::user()?->load('wallet'),
                'blogs' => $category->blogs()
                    ->latest()
                    ->paginate(20),
                'categories' => BlogCategory::all()
            ]);
        } else {
            return redirect()->back()->with('error', 'No such category exist');
        }
    }

    public function blogDetails($slug)
    {
        $blog = Blog::where('slug', $slug)->first();

        return Inertia::render('Blog/View', [
            'user' => Auth::user()?->load('wallet'),
            'blog' => $blog,
            'categories' => BlogCategory::all()
        ]);
    }

    public function horoscopeType($type)
    {
        return Inertia::render('Horoscope/Index', [
            'type' => ucfirst($type),
            'user' => Auth::user()?->load('wallet')
        ]);
    }

    public function horoscope(Request $request, $type, $sign)
    {

        $today = Carbon::today();
        $horoscope = null;
        $formattedDate = null;

        $user = Auth::user();
        $key = $request->input('key');

        $getOrCreateHoroscope = function (string $t, string $s, ?string $k, ?string $dStr = null) {
            $query = Horoscope::where('sign', $s)->where('type', $t);
            if ($t === 'daily' && $dStr) {
                $query->whereDate('date', $dStr);
            } elseif ($t === 'weekly' && $k) {
                $query->where('week_key', $k);
            } elseif ($t === 'monthly' && $k) {
                $query->where('month_key', $k);
            } elseif ($t === 'yearly' && $k) {
                $query->where('year_key', $k);
            }

            return $query->first() ?? Horoscope::create(app(AstroAiService::class)->buildHoroscopePayload($s, $t === 'yesterday' || $t === 'tomorrow' ? 'daily' : $t, $dStr));
        };

        if ($user && $user->hasRole('Admin') && $key) {
            // Admin can fetch specific key
            if ($type === 'daily' || $type === 'yesterday' || $type === 'tomorrow') {
                $date = Carbon::parse($key);
                $horoscope = $getOrCreateHoroscope('daily', $sign, null, $key);
                $formattedDate = $date->format('d M, Y');
            } elseif ($type === 'weekly') {
                $horoscope = $getOrCreateHoroscope('weekly', $sign, $key);
            } elseif ($type === 'monthly') {
                $horoscope = $getOrCreateHoroscope('monthly', $sign, $key);
            } elseif ($type === 'yearly') {
                $horoscope = $getOrCreateHoroscope('yearly', $sign, $key);
            }
        } else {
            if ($type === 'daily') {
                $horoscope = $getOrCreateHoroscope('daily', $sign, null, $today->format('Y-m-d'));
                $formattedDate = $today->format('d M, Y');
            } elseif ($type === 'yesterday') {
                $yesterday = Carbon::yesterday();
                $horoscope = $getOrCreateHoroscope('daily', $sign, null, $yesterday->format('Y-m-d'));
                $formattedDate = $yesterday->format('d M, Y');
            } elseif ($type === 'tomorrow') {
                $tomorrow = Carbon::tomorrow();
                $horoscope = $getOrCreateHoroscope('daily', $sign, null, $tomorrow->format('Y-m-d'));
                $formattedDate = $tomorrow->format('d M, Y');
            } elseif ($type === 'weekly') {
                $year = $today->year;
                $week = $today->weekOfYear;

                $weekKey = $year . '-' . $week;
                $horoscope = $getOrCreateHoroscope('weekly', $sign, $weekKey);

                $startOfWeek = Carbon::now()->setISODate($year, $week)->startOfWeek();
                $endOfWeek = Carbon::now()->setISODate($year, $week)->endOfWeek();
                $formattedDate = $startOfWeek->format('d M, Y') . ' - ' . $endOfWeek->format('d M, Y');
            } elseif ($type === 'monthly') {
                $monthKey = $today->format('Y-m');
                $horoscope = $getOrCreateHoroscope('monthly', $sign, $monthKey);
                $formattedDate = Carbon::createFromFormat('Y-m', $monthKey)->format('F, Y');
            } elseif ($type === 'yearly') {
                $yearKey = (string) $today->year;
                $horoscope = $getOrCreateHoroscope('yearly', $sign, $yearKey);
                $formattedDate = $yearKey;
            }
        }

        return Inertia::render('Horoscope/View', [
            'user' => Auth::user()?->load('wallet'),
            'sign' => ucfirst($sign),
            'type' => ucfirst($type),
            'date' => $formattedDate,
            'horoscope' => [
                'colors' => $horoscope->colors,
                'numbers' => $horoscope->numbers,
                'alphabets' => $horoscope->alphabets,
                'love' => $horoscope->love,
                'health' => $horoscope->health,
                'career' => $horoscope->career,
                'emotions' => $horoscope->emotions,
                'travel' => $horoscope->travel,
                'cosmic_tip' => $horoscope->cosmic_tip,
                'tip_for_singles' => $horoscope->tip_for_singles,
                'tip_for_couples' => $horoscope->tip_for_couples,
                'description' => $horoscope->description,
            ],
        ]);
    }

    public function terms()
    {
        return Inertia::render('Terms/Index', [
            'user' => Auth::user()?->load('wallet'),
        ]);
    }

    public function privacy()
    {
        return Inertia::render('Privacy/Index', [
            'user' => Auth::user()?->load('wallet'),
        ]);
    }

    public function refund()
    {
        return Inertia::render('RefundPolicy/Index', [
            'user' => Auth::user()?->load('wallet'),
        ]);
    }

    public function contact()
    {
        return Inertia::render('Contact/Index', [
            'user' => Auth::user()?->load('wallet'),
        ]);
    }

    public function callWebView($astrologer_id, $user_id){
        $user = User::findOrFail($user_id);
        Auth::login($user);

        return redirect()->route('user.call.show', $astrologer_id);
    }

    public function astrologerCallWebView($astrologer_id, $user_id){
        $astrologer = User::findOrFail($astrologer_id);
        Auth::login($astrologer);

        return redirect()->route('astrologer.calls', $user_id);
    }

}
