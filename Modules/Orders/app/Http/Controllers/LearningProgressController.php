<?php

namespace Modules\Orders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\ConsultationBooking;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Orders\Models\LearningActivity;
use Modules\Orders\Models\LessonProgress;
use Modules\Orders\Models\Order;
use Modules\Products\Models\Product;
use Modules\Users\Models\User;

class LearningProgressController extends Controller
{
    /**
     * تشخیص نوع مدل آموزشی محصول (ضبط‌شده، وبینار، آنلاین زنده، بوت‌کمپ حضوری، کتاب)
     */
    private function detectProgramMode(?Product $product): array
    {
        if (!$product) {
            return ['code' => 'recorded', 'label' => 'دوره ضبط‌شده'];
        }

        $childType = strtolower((string) ($product->child_type ?? ''));
        $title = (string) ($product->title ?? $product->name ?? '');
        $meta = is_array($product->book_meta) ? $product->book_meta : (is_string($product->book_meta) ? json_decode($product->book_meta, true) : []);
        $isWebinarType = (int) ($product->product_type_id ?? 0) === 12
            || ($product->product_type?->slug === 'webinar')
            || !empty($meta['event_format'])
            || !empty($meta['event_time_text']);

        if ($isWebinarType) {
            $isInPerson = $childType === 'in_person' || ($meta['event_format'] ?? '') === 'in_person' || str_contains($title, 'حضوری') || str_contains($title, 'سمینار');
            return $isInPerson
                ? ['code' => 'in_person', 'label' => 'سمینار حضوری']
                : ['code' => 'webinar', 'label' => 'وبینار آنلاین'];
        }

        if (!empty($product->book_meta) || ($product->product_type?->slug === 'printed-book') || str_contains($title, 'کتاب')) {
            return ['code' => 'book', 'label' => 'کتاب'];
        }

        if ($childType === 'in_person' || (!empty($product->location) && empty($product->meeting_link)) || str_contains($title, 'بوت‌کمپ') || str_contains($title, 'حضوری')) {
            return ['code' => 'in_person', 'label' => 'بوت‌کمپ حضوری'];
        }

        if (str_contains($title, 'وبینار')) {
            return ['code' => 'webinar', 'label' => 'وبینار آنلاین'];
        }

        if ($childType === 'online' || !empty($product->meeting_link) || str_contains($title, 'آنلاین')) {
            return ['code' => 'online', 'label' => 'دوره آنلاین زنده'];
        }

        return ['code' => 'recorded', 'label' => 'دوره ضبط‌شده'];
    }

    /**
     * محاسبه امتیاز سلامت رشد (0 تا 100)، سطح ریسک ریزش و پیشنهاد اقدام کوچینگ
     */
    private function calculateGrowthMetrics(
        string $programCode,
        int $percentage,
        int $watchedMinutes,
        int $completedEpisodes,
        int $daysSincePurchase,
        ?int $daysSinceActivity,
        int $rewatchCount,
        int $attendanceCount,
        int $coachNotesCount,
        int $extraEngagementCount = 0
    ): array {
        $score = 0;

        if ($programCode === 'in_person' || $programCode === 'webinar') {
            $attendanceScore = $attendanceCount > 0 ? 45 : ($daysSincePurchase <= 7 ? 22 : 8);
            $replayScore = min(35, (int) round($percentage * 0.35));
            $followUpScore = min(20, ($coachNotesCount * 7) + ($rewatchCount * 4) + ($extraEngagementCount * 3));
            $score = min(100, $attendanceScore + $replayScore + $followUpScore);
        } elseif ($programCode === 'book') {
            $baseScore = 40;
            $recencyScore = ($daysSinceActivity !== null && $daysSinceActivity <= 14) ? 35 : 15;
            $extraScore = min(25, ($extraEngagementCount * 5) + ($coachNotesCount * 7));
            $score = min(100, $baseScore + $recencyScore + $extraScore);
        } else {
            $progressScore = (int) round($percentage * 0.50);
            $recencyScore = 0;
            if ($daysSinceActivity !== null) {
                if ($daysSinceActivity <= 2) {
                    $recencyScore = 30;
                } elseif ($daysSinceActivity <= 5) {
                    $recencyScore = 24;
                } elseif ($daysSinceActivity <= 10) {
                    $recencyScore = 15;
                } elseif ($daysSinceActivity <= 20) {
                    $recencyScore = 7;
                }
            } elseif ($daysSincePurchase <= 3) {
                $recencyScore = 15;
            }

            $engagementScore = min(20, ($completedEpisodes * 2) + ($rewatchCount * 3) + ($coachNotesCount * 4) + ($extraEngagementCount * 2));
            $score = min(100, $progressScore + $recencyScore + $engagementScore);
        }

        if ($percentage >= 100) {
            $score = max($score, 92);
        }

        if ($score >= 75) {
            $riskLevel = 'low';
            $riskLabel = 'رشد عالی';
            $recommendedAction = $percentage >= 100
                ? 'پیشنهاد ورود به سطح بعدی کوچینگ یا بوت‌کمپ تخصصی'
                : 'ارسال پیام تشویقی و معرفی تمرین تکمیلی';
        } elseif ($score >= 45) {
            $riskLevel = 'medium';
            $riskLabel = 'نرمال';
            $recommendedAction = 'ارسال یادآور هفتگی و بررسی چالش‌های احتمالی در جلسات';
        } elseif ($score >= 25) {
            $riskLevel = 'high';
            $riskLabel = 'نیازمند پیگیری';
            $recommendedAction = 'تماس یا پیام پیگیری منتور برای رفع مانع توقف';
        } else {
            $riskLevel = 'critical';
            $riskLabel = 'ریسک ریزش';
            $recommendedAction = 'اقدام فوری کوچ: تماس تلفنی و تعیین برنامه اقدام کوتاه‌مدت';
        }

        return [
            'growth_score'       => $score,
            'risk_level'         => $riskLevel,
            'risk_label'         => $riskLabel,
            'recommended_action' => $recommendedAction,
        ];
    }

    /**
     * ثبت و همگام‌سازی پیشرفت دانشجو از سمت پلیر
     * POST /api/v1/front/learning/progress
     */
    public function recordProgress(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'product_id'          => 'required|integer',
            'episode_id'          => 'required|string|max:100',
            'is_completed'        => 'required|boolean',
            'progress_percentage' => 'nullable|integer|min:0|max:100',
            'watched_seconds'     => 'nullable|integer|min:0',
            'episode_title'       => 'nullable|string|max:255',
            'session_delta'       => 'nullable|integer|min:0',
        ]);

        $now = Carbon::now();

        $hasAnyPrior = LessonProgress::where('user_id', $user->id)
            ->where('product_id', $data['product_id'])
            ->exists();

        if (!$hasAnyPrior) {
            LearningActivity::create([
                'user_id'     => $user->id,
                'product_id'  => !empty($data['product_id']) ? (int) $data['product_id'] : null,
                'episode_id'  => $data['episode_id'],
                'action_type' => 'started_course',
                'description' => 'شروع یادگیری دوره',
                'meta'        => [
                    'episode_id' => $data['episode_id'],
                    'hour'       => (int) $now->format('H'),
                ],
            ]);
        }

        $existing = LessonProgress::where('user_id', $user->id)
            ->where('product_id', $data['product_id'])
            ->where('episode_id', $data['episode_id'])
            ->first();

        $wasCompleted = $existing?->is_completed ?? false;
        $prevWatched = (int) ($existing?->watched_seconds ?? 0);
        $incomingWatched = (int) ($data['watched_seconds'] ?? 0);
        $deltaSeconds = isset($data['session_delta'])
            ? (int) $data['session_delta']
            : max(0, $incomingWatched - $prevWatched);

        $newWatched = max($prevWatched, $incomingWatched);

        $record = LessonProgress::updateOrCreate(
            [
                'user_id'    => $user->id,
                'product_id' => $data['product_id'],
                'episode_id' => $data['episode_id'],
            ],
            [
                'is_completed'        => $wasCompleted || $data['is_completed'],
                'watched_seconds'     => $newWatched,
                'progress_percentage' => max((int) ($existing?->progress_percentage ?? 0), (int) ($data['progress_percentage'] ?? 0)),
                'last_watched_at'     => $now,
            ]
        );

        $title = $data['episode_title'] ?? "جلسه #{$data['episode_id']}";

        if ($deltaSeconds >= 25) {
            LearningActivity::create([
                'user_id'     => $user->id,
                'product_id'  => !empty($data['product_id']) ? (int) $data['product_id'] : null,
                'episode_id'  => $data['episode_id'],
                'action_type' => 'study_pulse',
                'description' => "مطالعه {$title}",
                'meta'        => [
                    'delta_seconds'       => $deltaSeconds,
                    'episode_title'       => $title,
                    'progress_percentage' => $record->progress_percentage,
                    'hour'                => (int) $now->format('H'),
                ],
            ]);
        }

        if ($wasCompleted && $deltaSeconds >= 30) {
            $recentRewatch = LearningActivity::where('user_id', $user->id)
                ->where('product_id', $data['product_id'])
                ->where('episode_id', $data['episode_id'])
                ->where('action_type', 'rewatched_episode')
                ->where('created_at', '>=', $now->copy()->subHours(6))
                ->exists();

            if (!$recentRewatch) {
                LearningActivity::create([
                    'user_id'     => $user->id,
                    'product_id'  => !empty($data['product_id']) ? (int) $data['product_id'] : null,
                    'episode_id'  => $data['episode_id'],
                    'action_type' => 'rewatched_episode',
                    'description' => "بازبینی مجدد {$title}",
                    'meta'        => [
                        'episode_title'   => $title,
                        'watched_seconds' => $newWatched,
                        'hour'            => (int) $now->format('H'),
                    ],
                ]);
            }
        }

        if (!$wasCompleted && $data['is_completed']) {
            LearningActivity::create([
                'user_id'     => $user->id,
                'product_id'  => !empty($data['product_id']) ? (int) $data['product_id'] : null,
                'episode_id'  => $data['episode_id'],
                'action_type' => 'completed_episode',
                'description' => "تکمیل {$title}",
                'meta'        => [
                    'episode_title'       => $title,
                    'progress_percentage' => $record->progress_percentage,
                    'watched_seconds'     => $newWatched,
                    'hour'                => (int) $now->format('H'),
                ],
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'پیشرفت با موفقیت ثبت شد',
            'data'    => $record,
        ]);
    }

    /**
     * ثبت رویدادهای تعاملی و رفتاری ۳۶۰ درجه دانشجو (وبینار، بوت‌کمپ، پادکست نیوپاد، کتاب، فایل و مشاوره)
     * POST /api/v1/front/learning/event
     */
    public function recordActivityEvent(Request $request)
    {
        $user = $request->user();

        $allowedActions = [
            'joined_webinar',
            'missed_event',
            'missed_event',
            'paused_video',
            'downloaded_resource',
            'downloaded_file',
            'submitted_exercise',
            'note_taken',
            'viewed_program_details',
            'viewed_podcast',
            'played_podcast',
            'podcast_progress',
            'completed_podcast',
            'rewatched_podcast',
            'downloaded_podcast',
            'viewed_newtalk',
            'played_newtalk',
            'newtalk_progress',
            'completed_newtalk',
            'rewatched_newtalk',
            'downloaded_newtalk',
            'viewed_episode',
            'downloaded_book',
            'booked_consultation',
        ];

        $data = $request->validate([
            'product_id'  => 'nullable|integer',
            'episode_id'  => 'nullable|string|max:100',
            'action_type' => 'required|string|in:' . implode(',', $allowedActions),
            'description' => 'nullable|string|max:255',
            'meta'        => 'nullable|array',
        ]);

        $defaultDescriptions = [
            'joined_webinar'         => 'ورود به جلسه آنلاین / وبینار',
            'missed_event'           => 'اعلام عدم حضور در رویداد (درخواست بازپخش)',
            'missed_event'           => 'اعلام عدم حضور در رویداد (درخواست بازپخش)',
            'paused_video'           => 'توقف و تمرکز روی بخشی از ویدیو',
            'downloaded_resource'    => 'دانلود فایل یا جزوه آموزشی',
            'downloaded_file'        => 'دانلود فایل پیوست دوره/بوت‌کمپ',
            'submitted_exercise'     => 'ارسال تمرین / کاربرگ رشد',
            'note_taken'             => 'ثبت یادداشت شخصی در حین یادگیری',
            'viewed_program_details' => 'مشاهده جزئیات بوت‌کمپ یا دوره آنلاین',
            'viewed_podcast'         => 'مشاهده صفحه پادکست (نیوپاد)',
            'played_podcast'         => 'شروع پخش پادکست (نیوپاد)',
            'podcast_progress'       => 'پالس پیشرفت گوش دادن به پادکست (نیوپاد)',
            'completed_podcast'      => 'تکمیل کامل پادکست (نیوپاد)',
            'rewatched_podcast'      => 'گوش دادن مجدد (تکرار) پادکست (نیوپاد)',
            'downloaded_podcast'     => 'دانلود فایل پادکست (نیوپاد)',
            'viewed_newtalk'         => 'مشاهده صفحه نیوتاک',
            'played_newtalk'         => 'شروع تماشا/پخش نیوتاک',
            'newtalk_progress'       => 'پالس پیشرفت تماشای نیوتاک',
            'completed_newtalk'      => 'تکمیل کامل نیوتاک',
            'rewatched_newtalk'      => 'تماشای مجدد (بازبینی) نیوتاک',
            'downloaded_newtalk'     => 'دانلود فایل نیوتاک',
            'viewed_episode'         => 'مشاهده جلسه دوره آموزشی',
            'downloaded_book'        => 'دانلود نسخه الکترونیکی کتاب',
            'booked_consultation'    => 'ثبت درخواست جلسه مشاوره / کوچینگ',
        ];

        $now = Carbon::now();
        $productId = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $episodeId = $data['episode_id'] ?? null;
        $incomingMeta = $data['meta'] ?? [];
        $itemKey = (string) ($incomingMeta['media_id'] ?? $incomingMeta['slug'] ?? $episodeId ?? $productId ?? '');

        // تشخیص خودکار تکرار / بازبینی مجدد برای نیوپاد و نیوتاک وقتی قبلاً تکمیل شده یا بیش از ۶ ساعت از پخش قبلی گذشته باشد
        if (in_array($data['action_type'], ['played_podcast', 'played_newtalk'], true) && $itemKey !== '') {
            $isPodcast = $data['action_type'] === 'played_podcast';
            $completedType = $isPodcast ? 'completed_podcast' : 'completed_newtalk';
            $rewatchType = $isPodcast ? 'rewatched_podcast' : 'rewatched_newtalk';

            $alreadyPlayed = LearningActivity::where('user_id', $user->id)
                ->whereIn('action_type', [$data['action_type'], $completedType])
                ->where(function ($q) use ($episodeId, $itemKey) {
                    if ($episodeId !== null) {
                        $q->where('episode_id', $episodeId);
                    }
                    $q->orWhere('meta->media_id', $itemKey)
                      ->orWhere('meta->slug', $itemKey);
                })
                ->orderByDesc('created_at')
                ->first();

            if ($alreadyPlayed && $alreadyPlayed->created_at->lt($now->copy()->subMinutes(20))) {
                $data['action_type'] = $rewatchType;
                $titleLabel = $incomingMeta['title'] ?? ($isPodcast ? 'پادکست نیوپاد' : 'نیوتاک');
                $data['description'] = ($isPodcast ? 'گوش دادن مجدد به نیوپاد: ' : 'تماشای مجدد نیوتاک: ') . $titleLabel;
            }
        }

        // جلوگیری از ثبت تکراری رویدادهای بازدید/پخش در بازه کوتاه 15 دقیقه‌ای
        if (in_array($data['action_type'], ['viewed_program_details', 'viewed_podcast', 'viewed_newtalk', 'played_podcast', 'played_newtalk'], true)) {
            $duplicateQuery = LearningActivity::where('user_id', $user->id)
                ->where('action_type', $data['action_type'])
                ->where('created_at', '>=', $now->copy()->subMinutes(15));

            if ($productId !== null) {
                $duplicateQuery->where('product_id', $productId);
            }
            if ($episodeId !== null) {
                $duplicateQuery->where('episode_id', $episodeId);
            }
            if ($itemKey !== '') {
                $duplicateQuery->where(function ($q) use ($episodeId, $itemKey) {
                    if ($episodeId !== null) {
                        $q->where('episode_id', $episodeId);
                    }
                    $q->orWhere('meta->media_id', $itemKey)
                      ->orWhere('meta->slug', $itemKey);
                });
            }

            if ($duplicateQuery->exists()) {
                return response()->json([
                    'success' => true,
                    'message' => 'رویداد قبلاً در این بازه ثبت شده است',
                ]);
            }
        }

        $meta = array_merge($data['meta'] ?? [], [
            'hour' => (int) $now->format('H'),
        ]);

        $activity = LearningActivity::create([
            'user_id'     => $user->id,
            'product_id'  => $productId,
            'episode_id'  => $episodeId,
            'action_type' => $data['action_type'],
            'description' => $data['description'] ?? $defaultDescriptions[$data['action_type']],
            'meta'        => $meta,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'رویداد رفتاری ثبت شد',
            'data'    => $activity,
        ]);
    }

    /**
     * دریافت وضعیت پیشرفت یک دوره برای کاربر
     * GET /api/v1/front/learning/progress/{productId}
     */
    public function userCourseProgress(Request $request, $productId)
    {
        $user = $request->user();

        $rows = LessonProgress::where('user_id', $user->id)
            ->where('product_id', $productId)
            ->orderByDesc('last_watched_at')
            ->get();

        $completedIds = $rows->where('is_completed', true)->pluck('episode_id')->values();
        $latestRow = $rows->first();

        return response()->json([
            'success'             => true,
            'product_id'          => (int) $productId,
            'completed_episodes'  => $completedIds,
            'progress_percentage' => $latestRow?->progress_percentage ?? 0,
            'last_episode_id'     => $latestRow?->episode_id,
            'last_watched_at'     => $latestRow?->last_watched_at,
        ]);
    }

    /**
     * پنل ادمین: داشبورد کلان تحلیل رفتار، روند مطالعه کل و گلوگاه‌های آموزشی
     * GET /api/v1/admin/learning/analytics
     */
    public function adminDashboardAnalytics(Request $request)
    {
        $now = Carbon::now();
        $startDate = $now->copy()->subDays(13)->startOfDay();

        $recentActivities = LearningActivity::where('created_at', '>=', $startDate)->get();

        $dailyTrend = [];
        for ($i = 13; $i >= 0; $i--) {
            $day = $now->copy()->subDays($i)->format('Y-m-d');
            $dayRows = $recentActivities->filter(fn($a) => $a->created_at->format('Y-m-d') === $day);

            $studySeconds = $dayRows->sum(fn($a) => (int) ($a->meta['delta_seconds'] ?? 0));
            $completions = $dayRows->where('action_type', 'completed_episode')->count();
            $webinarJoins = $dayRows->where('action_type', 'joined_webinar')->count();
            $podcastActions = $dayRows->whereIn('action_type', ['played_podcast', 'downloaded_podcast'])->count();

            $dailyTrend[] = [
                'date'            => $day,
                'study_minutes'   => (int) round($studySeconds / 60),
                'completions'     => $completions,
                'webinar_joins'   => $webinarJoins,
                'podcast_actions' => $podcastActions,
                'active_users'    => $dayRows->pluck('user_id')->unique()->count(),
            ];
        }

        $topRewatched = LearningActivity::with('product')
            ->where('action_type', 'rewatched_episode')
            ->whereNotNull('product_id')
            ->select('product_id', 'episode_id', DB::raw('COUNT(*) as rewatch_total'))
            ->groupBy('product_id', 'episode_id')
            ->orderByDesc('rewatch_total')
            ->limit(5)
            ->get()
            ->map(fn($row) => [
                'product_id'    => $row->product_id,
                'product_title' => $row->product?->title ?? 'دوره',
                'episode_id'    => $row->episode_id,
                'rewatch_total' => (int) $row->rewatch_total,
            ]);

        return response()->json([
            'success'       => true,
            'daily_trend'   => $dailyTrend,
            'top_rewatched' => $topRewatched,
        ]);
    }

    /**
     * پنل ادمین: لیست دانشجومحور پایش رشد (بدون تکرار ردیف‌های یک دانشجو)
     * GET /api/v1/admin/learning/students
     */
    public function adminStudentsOverview(Request $request)
    {
        $ordersQuery = Order::with(['user', 'product'])
            ->where(function ($q) {
                $q->where('payment_status', 'paid')
                    ->orWhereIn('status', ['processing', 'completed']);
            })
            ->orderByDesc('created_at');

        if ($search = trim((string) $request->get('q', ''))) {
            $ordersQuery->whereHas('user', function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('mobile', 'like', "%{$search}%");
            });
        }

        $orders = $ordersQuery->get();

        // گروه‌بندی سفارش‌های معتبر بر اساس دانشجو (هر دانشجو فقط یک ردیف جامع)
        $ordersByUser = $orders->filter(fn($o) => $o->user && $o->product)->groupBy('user_id');

        $allProgress = LessonProgress::select(
            'user_id',
            'product_id',
            DB::raw('MAX(progress_percentage) as max_progress'),
            DB::raw('SUM(CASE WHEN is_completed = 1 THEN 1 ELSE 0 END) as completed_count'),
            DB::raw('SUM(watched_seconds) as total_watched_seconds'),
            DB::raw('MAX(last_watched_at) as last_activity_at')
        )
            ->groupBy('user_id', 'product_id')
            ->get()
            ->keyBy(fn($row) => $row->user_id . '-' . $row->product_id);

        // تجمیع کل رویدادهای رفتاری هر دانشجو (شامل دوره، پادکست، کتاب و اقدامات کوچ)
        $activitiesByUser = LearningActivity::select(
            'user_id',
            'product_id',
            'action_type',
            DB::raw('COUNT(*) as total'),
            DB::raw('MAX(created_at) as latest_at')
        )
            ->groupBy('user_id', 'product_id', 'action_type')
            ->get()
            ->groupBy('user_id');

        // تعداد رزروهای مشاوره هر کاربر در صورت وجود جدول
        $consultationsByUser = collect();
        if (class_exists(ConsultationBooking::class) && Schema::hasTable('consultation_bookings')) {
            $consultationsByUser = ConsultationBooking::whereNotNull('user_id')
                ->select('user_id', DB::raw('COUNT(*) as total'))
                ->groupBy('user_id')
                ->pluck('total', 'user_id');
        }

        $now = Carbon::now();
        $statusFilter = $request->get('status');
        $programFilter = $request->get('program_type');
        $productFilter = $request->get('product_id');

        $summary = [
            'total_students'       => 0,
            'total_enrollments'    => 0,
            'active_count'         => 0,
            'slow_count'           => 0,
            'inactive_count'       => 0,
            'completed_count'      => 0,
            'not_started_count'    => 0,
            'high_risk_count'      => 0,
            'average_progress'     => 0,
            'average_growth_score' => 0,
        ];

        $progressSum = 0;
        $growthScoreSum = 0;
        $studentsList = [];

        foreach ($ordersByUser as $userId => $userOrders) {
            $user = $userOrders->first()->user;
            $uniqueUserOrders = $userOrders->unique('product_id')->values();
            $userActivities = $activitiesByUser->get($userId, collect());

            $programs = [];
            $programScores = [];
            $learningPercentages = [];
            $totalWatchedMinutes = 0;
            $totalCompletedEpisodes = 0;
            $latestActivity = null;
            $earliestPurchase = null;

            foreach ($uniqueUserOrders as $order) {
                $product = $order->product;
                $programMode = $this->detectProgramMode($product);
                $key = $userId . '-' . $product->id;
                $prog = $allProgress->get($key);
                $prodActs = $userActivities->where('product_id', $product->id);

                $percentage = (int) ($prog?->max_progress ?? 0);
                $completedCount = (int) ($prog?->completed_count ?? 0);
                $watchedMinutes = (int) round(($prog?->total_watched_seconds ?? 0) / 60);
                $rewatchCount = (int) ($prodActs->firstWhere('action_type', 'rewatched_episode')?->total ?? 0);
                $attendanceCount = (int) $prodActs->whereIn('action_type', ['joined_webinar',
            'missed_event',
            'missed_event', 'attended_bootcamp', 'attended_online_session'])->sum('total');
                $coachNotesCount = (int) $prodActs->whereIn('action_type', ['coach_note', 'action_plan_assigned', 'bootcamp_evaluation'])->sum('total');

                $prodLatestRaw = $prog?->last_activity_at ?? $prodActs->max('latest_at');
                $prodLastActivity = $prodLatestRaw ? Carbon::parse($prodLatestRaw) : null;

                if ($prodLastActivity && (!$latestActivity || $prodLastActivity->gt($latestActivity))) {
                    $latestActivity = $prodLastActivity;
                }
                if ($order->created_at && (!$earliestPurchase || $order->created_at->lt($earliestPurchase))) {
                    $earliestPurchase = $order->created_at;
                }

                $daysSincePurchase = $order->created_at ? (int) $order->created_at->diffInDays($now) : 0;
                $daysSinceProdActivity = $prodLastActivity ? (int) $prodLastActivity->diffInDays($now) : null;

                $metrics = $this->calculateGrowthMetrics(
                    $programMode['code'],
                    $percentage,
                    $watchedMinutes,
                    $completedCount,
                    $daysSincePurchase,
                    $daysSinceProdActivity,
                    $rewatchCount,
                    $attendanceCount,
                    $coachNotesCount
                );

                $programs[] = [
                    'product_id'          => $product->id,
                    'product_title'       => $product->title ?? $product->name,
                    'program_type'        => $programMode['code'],
                    'program_type_label'  => $programMode['label'],
                    'progress_percentage' => $programMode['code'] === 'recorded' ? $percentage : null,
                    'growth_score'        => $metrics['growth_score'],
                    'attendance_count'    => $attendanceCount,
                    'purchased_at'        => $order->created_at?->toIso8601String(),
                ];

                $programScores[] = $metrics['growth_score'];
                if ($programMode['code'] !== 'book') {
                    $learningPercentages[] = $percentage;
                }
                $totalWatchedMinutes += $watchedMinutes;
                $totalCompletedEpisodes += $completedCount;
            }

            // بررسی فعالیت‌های غیرمحصولی دانشجو (مثل پادکست نیوپاد)
            $globalLatestRaw = $userActivities->max('latest_at');
            if ($globalLatestRaw) {
                $globalLatest = Carbon::parse($globalLatestRaw);
                if (!$latestActivity || $globalLatest->gt($latestActivity)) {
                    $latestActivity = $globalLatest;
                }
            }

            // اعمال فیلتر نوع برنامه یا شناسه محصول در صورت انتخاب در پنل ادمین
            if ($programFilter && !collect($programs)->contains('program_type', $programFilter)) {
                continue;
            }
            if ($productFilter && !collect($programs)->contains('product_id', (int) $productFilter)) {
                continue;
            }

            $podcastCount = (int) $userActivities->whereIn('action_type', [
                'played_podcast', 'completed_podcast', 'rewatched_podcast', 'downloaded_podcast',
                'played_newtalk', 'completed_newtalk', 'rewatched_newtalk', 'downloaded_newtalk'
            ])->sum('total');
            $bookDownloadsCount = (int) $userActivities->where('action_type', 'downloaded_book')->sum('total');
            $coachNotesTotal = (int) $userActivities->whereIn('action_type', ['coach_note', 'action_plan_assigned', 'prescribed_task', 'bootcamp_evaluation'])->sum('total');
            $consultationsCount = (int) ($consultationsByUser->get($userId, 0));

            $avgProgress = count($learningPercentages) > 0
                ? (int) round(array_sum($learningPercentages) / count($learningPercentages))
                : 0;

            $bonusEngagement = min(12, ($podcastCount * 2) + ($bookDownloadsCount * 2) + ($consultationsCount * 4));
            $baseGrowthScore = count($programScores) > 0
                ? (int) round(array_sum($programScores) / count($programScores))
                : 0;
            $overallGrowthScore = min(100, $baseGrowthScore + $bonusEngagement);

            $daysSinceFirstPurchase = $earliestPurchase ? (int) $earliestPurchase->diffInDays($now) : 0;
            $daysSinceActivity = $latestActivity ? (int) $latestActivity->diffInDays($now) : null;

            $hasAnyAttendance = collect($programs)->sum('attendance_count') > 0;
            $allCompleted = count($learningPercentages) > 0 && $avgProgress >= 100;

            if ($allCompleted || ($hasAnyAttendance && count($learningPercentages) === 0)) {
                $statusCode = 'completed';
                $statusLabel = 'تکمیل / حضور ثبت‌شده';
            } elseif (!$latestActivity && $avgProgress === 0) {
                if ($daysSinceFirstPurchase > 7) {
                    $statusCode = 'inactive';
                    $statusLabel = 'بدون شروع (نیازمند پیگیری)';
                } else {
                    $statusCode = 'not_started';
                    $statusLabel = 'تازه‌ثبت‌نام';
                }
            } elseif ($daysSinceActivity !== null && $daysSinceActivity <= 7) {
                $statusCode = 'active';
                $statusLabel = 'فعال و در مسیر رشد';
            } elseif ($daysSinceActivity !== null && $daysSinceActivity <= 14) {
                $statusCode = 'slow';
                $statusLabel = 'کاهش ریتم فعالیت';
            } else {
                $statusCode = 'inactive';
                $statusLabel = 'متوقف‌شده';
            }

            if ($overallGrowthScore >= 75) {
                $riskLevel = 'low';
                $riskLabel = 'رشد عالی';
                $recommendedAction = 'پیشنهاد ورود به سطح بعدی کوچینگ یا بوت‌کمپ تخصصی';
            } elseif ($overallGrowthScore >= 45) {
                $riskLevel = 'medium';
                $riskLabel = 'نرمال';
                $recommendedAction = 'ارسال یادآور هفتگی و پیگیری ریتم مطالعه';
            } elseif ($overallGrowthScore >= 25) {
                $riskLevel = 'high';
                $riskLabel = 'نیازمند پیگیری';
                $recommendedAction = 'تماس یا پیام منتور برای رفع مانع توقف';
            } else {
                $riskLevel = 'critical';
                $riskLabel = 'ریسک ریزش';
                $recommendedAction = 'اقدام فوری کوچ: تماس تلفنی و تعیین برنامه اقدام';
            }

            $summary['total_students']++;
            $summary['total_enrollments'] += count($programs);
            $summary[$statusCode . '_count']++;
            if (in_array($riskLevel, ['high', 'critical'], true)) {
                $summary['high_risk_count']++;
            }
            $progressSum += $avgProgress;
            $growthScoreSum += $overallGrowthScore;

            if ($statusFilter) {
                if ($statusFilter === 'high_risk' && !in_array($riskLevel, ['high', 'critical'], true)) {
                    continue;
                } elseif ($statusFilter !== 'high_risk' && $statusFilter !== $statusCode) {
                    continue;
                }
            }

            $studentsList[] = [
                'user_id'              => $user->id,
                'full_name'            => $user->full_name ?? 'کاربر بدون نام',
                'avatar'               => $user->avatar ?? $user->profile_image ?? $user->image ?? null,
                'avatar_url'           => $user->avatar_url ?? ($user->avatar ? 'https://api.ehsanamirian.com/' . ltrim($user->avatar, '/') : null),
                'avatar'               => $user->avatar ?? $user->profile_image ?? $user->image ?? null,
                'mobile'               => $user->mobile,
                'programs'             => $programs,
                'programs_count'       => count($programs),
                'progress_percentage'  => $avgProgress,
                'watched_minutes'      => $totalWatchedMinutes,
                'completed_episodes'   => $totalCompletedEpisodes,
                'podcast_count'        => $podcastCount,
                'book_downloads_count' => $bookDownloadsCount,
                'consultations_count'  => $consultationsCount,
                'coach_notes_count'    => $coachNotesTotal,
                'last_activity_at'     => $latestActivity?->toIso8601String(),
                'days_since_activity'  => $daysSinceActivity,
                'status_code'          => $statusCode,
                'status_label'         => $statusLabel,
                'growth_score'         => $overallGrowthScore,
                'risk_level'           => $riskLevel,
                'risk_label'           => $riskLabel,
                'recommended_action'   => $recommendedAction,
            ];
        }

        if ($summary['total_students'] > 0) {
            $summary['average_progress'] = round($progressSum / $summary['total_students'], 1);
            $summary['average_growth_score'] = round($growthScoreSum / $summary['total_students'], 1);
        }

        return response()->json([
            'success' => true,
            'summary' => $summary,
            'data'    => $studentsList,
        ]);
    }

    /**
     * پنل ادمین: پرونده جامع ۳۶۰ درجه یک دانشجو (دوره‌ها، بوت‌کمپ‌ها، پادکست‌ها، کتاب‌ها و مشاوره‌ها)
     * GET /api/v1/admin/learning/students/{userId}
     */
    public function adminStudentDetailReport(Request $request, $userId)
    {
        $user = User::findOrFail($userId);

        $orders = Order::with('product')
            ->where('user_id', $user->id)
            ->where(function ($q) {
                $q->where('payment_status', 'paid')
                    ->orWhereIn('status', ['processing', 'completed']);
            })
            ->orderByDesc('created_at')
            ->get()
            ->unique('product_id')
            ->values();

        $allUserActivities = LearningActivity::with('product')
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->get();

        $coursesReport = [];
        $now = Carbon::now();

        foreach ($orders as $order) {
            if (!$order->product) {
                continue;
            }

            $productId = $order->product_id;
            $programMode = $this->detectProgramMode($order->product);

            $progressRows = LessonProgress::where('user_id', $user->id)
                ->where('product_id', $productId)
                ->orderBy('last_watched_at')
                ->get();

            $percentage = (int) ($progressRows->max('progress_percentage') ?? 0);
            $watchedMinutes = (int) round($progressRows->sum('watched_seconds') / 60);

            $cohortAverage = (float) LessonProgress::where('product_id', $productId)
                ->select('user_id', DB::raw('MAX(progress_percentage) as user_max'))
                ->groupBy('user_id')
                ->get()
                ->avg('user_max');

            $activities = $allUserActivities
                ->where('product_id', $productId)
                ->sortBy('created_at')
                ->values();

            $chartSeries = [
                [
                    'date'       => $order->created_at?->format('Y-m-d'),
                    'percentage' => 0,
                    'event'      => 'ثبت‌نام / خرید',
                ],
            ];

            foreach ($activities as $act) {
                if (isset($act->meta['progress_percentage'])) {
                    $chartSeries[] = [
                        'date'       => $act->created_at->format('Y-m-d'),
                        'percentage' => (int) $act->meta['progress_percentage'],
                        'event'      => $act->description,
                    ];
                }
            }

            $dailyPulse = [];
            for ($i = 13; $i >= 0; $i--) {
                $dayStr = $now->copy()->subDays($i)->format('Y-m-d');
                $dayActs = $activities->filter(fn($a) => $a->created_at->format('Y-m-d') === $dayStr);
                $mins = (int) round($dayActs->sum(fn($a) => (int) ($a->meta['delta_seconds'] ?? 0)) / 60);
                if ($mins === 0 && $dayActs->count() > 0) {
                    $mins = $dayActs->count() * 5;
                }
                $dailyPulse[] = [
                    'date'    => $dayStr,
                    'minutes' => $mins,
                    'events'  => $dayActs->count(),
                ];
            }

            $rewatchByEpisode = $activities
                ->where('action_type', 'rewatched_episode')
                ->groupBy('episode_id')
                ->map->count();

            $titleByEpisode = $activities
                ->filter(fn($a) => !empty($a->episode_id) && !empty($a->meta['episode_title']))
                ->groupBy('episode_id')
                ->map(fn($grp) => $grp->last()->meta['episode_title']);

            $episodesBreakdown = $progressRows->map(function ($row) use ($rewatchByEpisode, $titleByEpisode) {
                return [
                    'episode_id'      => $row->episode_id,
                    'episode_title'   => $titleByEpisode->get($row->episode_id) ?? "جلسه #{$row->episode_id}",
                    'is_completed'    => (bool) $row->is_completed,
                    'watched_minutes' => (int) round(($row->watched_seconds ?? 0) / 60),
                    'rewatch_count'   => (int) ($rewatchByEpisode->get($row->episode_id) ?? 0),
                    'last_watched_at' => $row->last_watched_at?->toIso8601String(),
                ];
            })->values();

            $coachingNotes = $activities
                ->whereIn('action_type', ['coach_note', 'action_plan_assigned', 'attended_bootcamp', 'attended_online_session', 'missed_event', 'bootcamp_evaluation'])
                ->sortByDesc('created_at')
                ->values()
                ->map(fn($a) => [
                    'id'          => $a->id,
                    'action_type' => $a->action_type,
                    'description' => $a->description,
                    'meta'        => $a->meta,
                    'created_at'  => $a->created_at->toIso8601String(),
                ]);

            $lastActivity = $progressRows->max('last_watched_at')
                ? Carbon::parse($progressRows->max('last_watched_at'))
                : ($activities->last()?->created_at);

            $growthMetrics = $this->calculateGrowthMetrics(
                $programMode['code'],
                $percentage,
                $watchedMinutes,
                $progressRows->where('is_completed', true)->count(),
                $order->created_at ? (int) $order->created_at->diffInDays($now) : 0,
                $lastActivity ? (int) $lastActivity->diffInDays($now) : null,
                (int) $rewatchByEpisode->sum(),
                $activities->whereIn('action_type', ['joined_webinar',
            'missed_event',
            'missed_event', 'attended_bootcamp', 'attended_online_session'])->count(),
                $coachingNotes->count()
            );

            $coursesReport[] = [
                'product_id'          => $productId,
                'product_title'       => $order->product->title ?? $order->product->name,
                'program_type'        => $programMode['code'],
                'program_type_label'  => $programMode['label'],
                'purchased_at'        => $order->created_at?->toIso8601String(),
                'days_since_purchase' => $order->created_at ? (int) $order->created_at->diffInDays($now) : 0,
                'progress_percentage' => $programMode['code'] === 'recorded' ? $percentage : null,
                'cohort_average'      => round($cohortAverage, 1),
                'completed_episodes'  => $progressRows->where('is_completed', true)->count(),
                'watched_minutes'     => $watchedMinutes,
                'growth_score'        => $growthMetrics['growth_score'],
                'risk_level'          => $growthMetrics['risk_level'],
                'risk_label'          => $growthMetrics['risk_label'],
                'recommended_action'  => $growthMetrics['recommended_action'],
                'chart_series'        => $chartSeries,
                'daily_pulse'         => $dailyPulse,
                'episodes_breakdown'  => $episodesBreakdown,
                'coaching_notes'      => $coachingNotes,
            ];
        }

        // تایم‌لاین یکپارچه کل رفتارهای دانشجو (دوره + نیوپاد + نیوتاک + کتاب + بوت‌کمپ + کوچینگ)
        $unifiedTimeline = $allUserActivities
            ->whereNotIn('action_type', ['study_pulse', 'podcast_progress', 'newtalk_progress'])
            ->values()
            ->map(fn($a) => [
                'id'            => $a->id,
                'product_id'    => $a->product_id,
                'product_title' => $a->product?->title ?? ($a->meta['program_title'] ?? ($a->meta['title'] ?? null)),
                'action_type'   => $a->action_type,
                'description'   => $a->description,
                'meta'          => $a->meta,
                'created_at'    => $a->created_at->toIso8601String(),
            ]);

        // تجمیع هوشمند و راستی‌آزمایی نیوپاد و نیوتاک (دانلود در برابر گوش دادن/تماشای واقعی + دفعات تکرار)
        $mediaActs = $allUserActivities->whereIn('action_type', [
            'viewed_podcast', 'played_podcast', 'podcast_progress', 'completed_podcast', 'rewatched_podcast', 'downloaded_podcast',
            'viewed_newtalk', 'played_newtalk', 'newtalk_progress', 'completed_newtalk', 'rewatched_newtalk', 'downloaded_newtalk',
        ]);

        $mediaGroups = [];
        foreach ($mediaActs as $act) {
            $m = is_array($act->meta) ? $act->meta : [];
            $isNewtalk = str_contains($act->action_type, 'newtalk') || (($m['media_type'] ?? '') === 'newtalk');
            $typeKey = $isNewtalk ? 'newtalk' : 'newpad';
            $rawId = (string) ($m['media_id'] ?? $m['slug'] ?? $act->episode_id ?? $act->product_id ?? '');
            $title = trim((string) ($m['title'] ?? preg_replace('/^(مشاهده صفحه پادکست \(نیوپاد\):|شروع پخش پادکست \(نیوپاد\):|گوش دادن به پادکست:|دانلود پادکست:|مشاهده نیوتاک:|تماشای نیوتاک:|دانلود نیوتاک:)\s*/u', '', (string) $act->description)));
            if ($title === '') {
                $title = $isNewtalk ? 'اپیزود نیوتاک' : 'اپیزود نیوپاد';
            }
            $groupKey = $typeKey . ':' . ($rawId !== '' ? $rawId : md5($title));

            if (!isset($mediaGroups[$groupKey])) {
                $mediaGroups[$groupKey] = [
                    'key'              => $groupKey,
                    'media_type'       => $typeKey,
                    'media_type_label' => $isNewtalk ? 'نیوتاک' : 'نیوپاد',
                    'media_id'         => $rawId ?: null,
                    'slug'             => $m['slug'] ?? null,
                    'title'            => $title,
                    'viewed_count'     => 0,
                    'play_count'       => 0,
                    'replay_count'     => 0,
                    'download_count'   => 0,
                    'max_progress'     => 0,
                    'watched_seconds'  => 0,
                    'duration_seconds' => 0,
                    'is_completed'     => false,
                    'last_activity_at' => $act->created_at->toIso8601String(),
                ];
            }

            if ($act->created_at->toIso8601String() > $mediaGroups[$groupKey]['last_activity_at']) {
                $mediaGroups[$groupKey]['last_activity_at'] = $act->created_at->toIso8601String();
            }

            if (in_array($act->action_type, ['viewed_podcast', 'viewed_newtalk'], true)) {
                $mediaGroups[$groupKey]['viewed_count']++;
            }
            if (in_array($act->action_type, ['played_podcast', 'played_newtalk'], true)) {
                $mediaGroups[$groupKey]['play_count']++;
            }
            if (in_array($act->action_type, ['rewatched_podcast', 'rewatched_newtalk'], true)) {
                $mediaGroups[$groupKey]['replay_count']++;
                $mediaGroups[$groupKey]['play_count']++;
            }
            if (in_array($act->action_type, ['downloaded_podcast', 'downloaded_newtalk'], true)) {
                $mediaGroups[$groupKey]['download_count']++;
            }
            if (in_array($act->action_type, ['completed_podcast', 'completed_newtalk'], true)) {
                $mediaGroups[$groupKey]['is_completed'] = true;
                $mediaGroups[$groupKey]['max_progress'] = 100;
            }

            $pct = (int) ($m['progress_percentage'] ?? 0);
            if ($pct > $mediaGroups[$groupKey]['max_progress']) {
                $mediaGroups[$groupKey]['max_progress'] = min(100, $pct);
            }
            if ($mediaGroups[$groupKey]['max_progress'] >= 90) {
                $mediaGroups[$groupKey]['is_completed'] = true;
            }

            $wSec = (int) ($m['watched_seconds'] ?? 0);
            $dDelta = (int) ($m['delta_seconds'] ?? 0);
            if ($wSec > $mediaGroups[$groupKey]['watched_seconds']) {
                $mediaGroups[$groupKey]['watched_seconds'] = $wSec;
            } elseif ($dDelta > 0) {
                $mediaGroups[$groupKey]['watched_seconds'] += $dDelta;
            }

            $dur = (int) ($m['duration_seconds'] ?? 0);
            if ($dur > $mediaGroups[$groupKey]['duration_seconds']) {
                $mediaGroups[$groupKey]['duration_seconds'] = $dur;
            }
        }

        $mediaAudit = collect(array_values($mediaGroups))->map(function ($item) {
            $watchedMin = (int) round($item['watched_seconds'] / 60);
            $durationMin = (int) round($item['duration_seconds'] / 60);
            if ($watchedMin === 0 && $item['watched_seconds'] > 0) {
                $watchedMin = 1;
            }

            if ($item['is_completed'] || $item['max_progress'] >= 85) {
                $verdictCode = 'completed';
                $verdictLabel = $item['media_type'] === 'newtalk' ? 'تماشای کامل تأیید شد' : 'شنیدن کامل تأیید شد';
            } elseif ($item['download_count'] > 0 && $item['max_progress'] < 15 && $item['watched_seconds'] < 30) {
                $verdictCode = 'downloaded_only';
                $verdictLabel = 'فقط دانلود کرده (پخش واقعی ثبت نشده)';
            } elseif ($item['max_progress'] > 0 || $item['watched_seconds'] >= 15 || $item['play_count'] > 0) {
                $verdictCode = 'in_progress';
                $verdictLabel = 'در حال مطالعه / نیمه‌تمام';
            } else {
                $verdictCode = 'viewed_only';
                $verdictLabel = 'فقط صفحه را باز کرده';
            }

            $item['watched_minutes'] = $watchedMin;
            $item['duration_minutes'] = $durationMin;
            $item['verdict_code'] = $verdictCode;
            $item['verdict_label'] = $verdictLabel;
            return $item;
        })->sortByDesc('last_activity_at')->values();

        // تمام تجویزها، برنامه‌های اقدام رشد و یادداشت‌های کوچینگ دکتر + پایش انجام و ریاکشن دانشجو
        $actionTypeLabels = [
            'prescribed_task'         => 'تجویز و تکلیف دکتر',
            'action_plan_assigned'    => 'برنامه اقدام رشد (Action Plan)',
            'coach_note'              => 'یادداشت کوچینگ و پیگیری',
            'bootcamp_evaluation'     => 'ارزیابی عملی منتور',
            'attended_bootcamp'       => 'حضور در بوت‌کمپ حضوری',
            'attended_online_session' => 'حضور در جلسه آنلاین / وبینار',
            'missed_event'            => 'عدم حضور در رویداد (پیشنهاد بازپخش)',
        ];

        $prescribedTasks = $allUserActivities
            ->whereIn('action_type', array_keys($actionTypeLabels))
            ->sortByDesc('created_at')
            ->values()
            ->map(function ($task) use ($mediaAudit, $coursesReport, $actionTypeLabels) {
                $m = is_array($task->meta) ? $task->meta : [];
                $targetType = $m['target_type'] ?? 'custom';
                $targetTitle = mb_strtolower(trim((string) ($m['target_title'] ?? $m['note'] ?? '')));
                $isActionable = in_array($task->action_type, ['prescribed_task', 'action_plan_assigned'], true);
                $autoCompleted = (bool) ($m['manual_completed'] ?? false);
                $progressEvidence = null;

                if (!$autoCompleted && $targetTitle !== '') {
                    if (in_array($targetType, ['newpad', 'newtalk', 'media'], true)) {
                        $matchedMedia = $mediaAudit->first(function ($item) use ($targetTitle) {
                            return str_contains(mb_strtolower($item['title']), $targetTitle)
                                || str_contains($targetTitle, mb_strtolower($item['title']));
                        });
                        if ($matchedMedia) {
                            $progressEvidence = $matchedMedia['max_progress'] . '% (' . $matchedMedia['verdict_label'] . ')';
                            if ($matchedMedia['max_progress'] >= 70 || $matchedMedia['is_completed']) {
                                $autoCompleted = true;
                            }
                        }
                    } elseif ($targetType === 'course') {
                        $matchedCourse = collect($coursesReport)->first(function ($c) use ($targetTitle) {
                            return str_contains(mb_strtolower($c['product_title']), $targetTitle);
                        });
                        if ($matchedCourse && ($matchedCourse['progress_percentage'] ?? 0) >= 80) {
                            $autoCompleted = true;
                            $progressEvidence = $matchedCourse['progress_percentage'] . '% پیشرفت دوره';
                        }
                    }
                }

                return [
                    'id'                => $task->id,
                    'action_type'       => $task->action_type,
                    'action_label'      => $actionTypeLabels[$task->action_type] ?? 'تجویز دکتر',
                    'is_actionable'     => $isActionable,
                    'description'       => $task->description,
                    'meta'              => $m,
                    'is_completed'      => $autoCompleted,
                    'student_note'      => $m['student_note'] ?? null,
                    'completed_at'      => $m['completed_at'] ?? null,
                    'progress_evidence' => $progressEvidence,
                    'created_at'        => $task->created_at->toIso8601String(),
                ];
            });

        // فعالیت‌های پادکست نیوپاد و نیوتاک (سازگاری با نسخه قبلی + داده‌های جدید)
        $podcastActivities = $allUserActivities
            ->whereIn('action_type', [
                'played_podcast', 'completed_podcast', 'rewatched_podcast', 'downloaded_podcast',
                'played_newtalk', 'completed_newtalk', 'rewatched_newtalk', 'downloaded_newtalk'
            ])
            ->values()
            ->map(fn($a) => [
                'id'          => $a->id,
                'action_type' => $a->action_type,
                'description' => $a->description,
                'meta'        => $a->meta,
                'created_at'  => $a->created_at->toIso8601String(),
            ]);

        // تاریخچه مشاوره‌ها در صورت وجود
        $consultations = [];
        if (class_exists(ConsultationBooking::class) && Schema::hasTable('consultation_bookings')) {
            $consultations = ConsultationBooking::where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn($c) => [
                    'id'          => $c->id,
                    'status'      => $c->status ?? 'pending',
                    'topic'       => $c->topic ?? ($c->notes ?? 'جلسه مشاوره'),
                    'booked_date' => $c->booked_date ?? $c->created_at?->toIso8601String(),
                    'created_at'  => $c->created_at?->toIso8601String(),
                ])
                ->values();
        }

        return response()->json([
            'success' => true,
            'student' => [
                'id'               => $user->id,
                'full_name'        => $user->full_name ?? 'کاربر',
                'avatar_url'       => $user->avatar_url ?? ($user->avatar ? 'https://api.ehsanamirian.com/' . ltrim($user->avatar, '/') : null),
                'avatar'           => $user->avatar ?? $user->profile_image ?? $user->image ?? null,
                'mobile'           => $user->mobile,
                'total_programs'   => count($coursesReport),
                'podcast_count'    => $podcastActivities->count(),
                'consultations_count' => count($consultations),
                'avg_growth_score' => count($coursesReport) > 0
                    ? round(collect($coursesReport)->avg('growth_score'), 1)
                    : 0,
            ],
            'courses'            => $coursesReport,
            'podcast_activities' => $podcastActivities,
            'media_audit'        => $mediaAudit,
            'prescribed_tasks'   => $prescribedTasks,
            'media_audit'        => $mediaAudit,
            'prescribed_tasks'   => $prescribedTasks,
            'consultations'      => $consultations,
            'unified_timeline'   => $unifiedTimeline,
        ]);
    }

    /**
     * پنل ادمین: ثبت یادداشت کوچینگ، برنامه اقدام، حضور در بوت‌کمپ/وبینار یا نمره ارزیابی عملی
     * POST /api/v1/admin/learning/students/{userId}/coaching-action
     */
    public function storeCoachingAction(Request $request, $userId)
    {
        $admin = $request->user();
        $student = User::findOrFail($userId);

        $data = $request->validate([
            'product_id'   => 'nullable|integer',
            'action_type'  => 'required|string|in:coach_note,action_plan_assigned,prescribed_task,attended_bootcamp,attended_online_session,missed_event,bootcamp_evaluation',
            'note'         => 'required|string|max:1000',
            'score'        => 'nullable|integer|min:0|max:100',
            'due_date'     => 'nullable|string|max:50',
            'target_type'  => 'nullable|string|in:newpad,newtalk,course,webinar,custom',
            'target_title' => 'nullable|string|max:255',
        ]);

        $prefixes = [
            'coach_note'              => 'یادداشت کوچینگ',
            'action_plan_assigned'    => 'برنامه اقدام رشد (Action Plan)',
            'prescribed_task'         => 'تجویز و تکلیف دکتر',
            'attended_bootcamp'       => 'ثبت حضور در بوت‌کمپ حضوری',
            'attended_online_session' => 'ثبت حضور در جلسه آنلاین/وبینار',
            'missed_event'            => 'عدم حضور در رویداد (غیبت)',
            'bootcamp_evaluation'     => 'ارزیابی عملی منتور',
        ];

        $description = $prefixes[$data['action_type']] . ': ' . $data['note'];

        $activity = LearningActivity::create([
            'user_id'     => $student->id,
            'product_id'  => !empty($data['product_id']) ? (int) $data['product_id'] : null,
            'action_type' => $data['action_type'],
            'description' => $description,
            'meta'        => [
                'coach_id'   => $admin?->id,
                'coach_name' => $admin?->full_name ?? 'مدیر / کوچ',
                'note'       => $data['note'],
                'score'      => $data['score'] ?? null,
                'due_date'     => $data['due_date'] ?? null,
                'target_type'  => $data['target_type'] ?? 'custom',
                'target_title' => $data['target_title'] ?? null,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'اقدام کوچینگ با موفقیت در پرونده دانشجو ثبت شد.',
            'data'    => $activity,
        ]);
    }

    /**
     * داشبورد کاربر: دریافت تجویزهای دکتر، برنامه اقدام، یادداشت‌های کوچینگ و نمرات ارزیابی
     * GET /api/v1/front/user/coaching
     */
    public function userCoachingOverview(Request $request)
    {
        $user = $request->user();

        $activities = LearningActivity::with('product:id,title,slug,main_image')
            ->where('user_id', $user->id)
            ->whereIn('action_type', [
                'prescribed_task',
                'action_plan_assigned',
                'coach_note',
                'bootcamp_evaluation',
                'attended_bootcamp',
                'attended_online_session',
                'missed_event',
            ])
            ->orderByDesc('created_at')
            ->get();

        $mediaActivities = LearningActivity::where('user_id', $user->id)
            ->whereIn('action_type', [
                'played_podcast', 'completed_podcast', 'rewatched_podcast',
                'played_newtalk', 'completed_newtalk', 'rewatched_newtalk',
                'media_progress', 'completed_episode'
            ])
            ->get();

        $items = $activities->map(function ($act) use ($mediaActivities) {
            $m = is_array($act->meta) ? $act->meta : [];
            $targetType = $m['target_type'] ?? 'custom';
            $targetTitle = mb_strtolower(trim((string) ($m['target_title'] ?? '')));
            $isCompleted = (bool) ($m['manual_completed'] ?? false);
            $progressEvidence = null;

            if (!$isCompleted && in_array($act->action_type, ['prescribed_task', 'action_plan_assigned'], true) && $targetTitle !== '') {
                $matched = $mediaActivities->first(function ($ma) use ($targetTitle) {
                    $mm = is_array($ma->meta) ? $ma->meta : [];
                    $t = mb_strtolower((string) ($mm['title'] ?? $ma->description ?? ''));
                    $pct = (int) ($mm['progress_percentage'] ?? $mm['progress'] ?? 0);
                    return $t !== '' && (str_contains($t, $targetTitle) || str_contains($targetTitle, $t))
                        && ($pct >= 70 || str_contains($ma->action_type, 'completed'));
                });
                if ($matched) {
                    $isCompleted = true;
                    $progressEvidence = 'تکمیل‌شده بر اساس پایش خودکار سیستم';
                }
            }

            $typeLabels = [
                'prescribed_task'         => 'تجویز و تکلیف دکتر',
                'action_plan_assigned'    => 'برنامه اقدام رشد (Action Plan)',
                'coach_note'              => 'یادداشت کوچینگ و پیگیری',
                'bootcamp_evaluation'     => 'ارزیابی عملی منتور',
                'attended_bootcamp'       => 'حضور در بوت‌کمپ حضوری',
                'attended_online_session' => 'حضور در جلسه آنلاین / وبینار',
            'missed_event'            => 'عدم حضور در رویداد (پیشنهاد بازپخش)',
            ];

            $targetLabels = [
                'newpad'  => 'پادکست نیوپاد',
                'newtalk' => 'گفتمان نیوتاک',
                'course'  => 'دوره آموزشی',
                'webinar' => 'وبینار / رویداد',
                'custom'  => 'تمرین و اقدام شخصی',
            ];

            return [
                'id'                => $act->id,
                'action_type'       => $act->action_type,
                'action_label'      => $typeLabels[$act->action_type] ?? 'توصیه دکتر',
                'target_type'       => $targetType,
                'target_label'      => $targetLabels[$targetType] ?? 'تجویز دکتر',
                'target_title'      => $m['target_title'] ?? ($act->product?->title ?? null),
                'product'           => $act->product ? [
                    'id'    => $act->product->id,
                    'title' => $act->product->title,
                    'slug'  => $act->product->slug,
                ] : null,
                'note'              => $m['note'] ?? $act->description,
                'description'       => $act->description,
                'coach_name'        => $m['coach_name'] ?? 'دکتر احسان امیریان',
                'score'             => isset($m['score']) && $m['score'] !== null ? (int) $m['score'] : null,
                'due_date'          => $m['due_date'] ?? null,
                'is_actionable'     => in_array($act->action_type, ['prescribed_task', 'action_plan_assigned'], true),
                'is_completed'      => $isCompleted,
                'completed_at'      => $m['completed_at'] ?? null,
                'student_note'      => $m['student_note'] ?? null,
                'progress_evidence' => $progressEvidence,
                'created_at'        => $act->created_at?->toIso8601String(),
            ];
        })->values();

        $actionableItems = $items->where('is_actionable', true);

        return response()->json([
            'success' => true,
            'summary' => [
                'total_items'       => $items->count(),
                'total_tasks'       => $actionableItems->count(),
                'completed_tasks'   => $actionableItems->where('is_completed', true)->count(),
                'pending_tasks'     => $actionableItems->where('is_completed', false)->count(),
                'coach_notes_count' => $items->where('action_type', 'coach_note')->count(),
            ],
            'items' => $items,
        ]);
    }

    /**
     * داشبورد کاربر: ثبت انجام شدن تکلیف یا برنامه اقدام توسط دانشجو
     * POST /api/v1/front/user/coaching/{activityId}/complete
     */
    public function completePrescribedTask(Request $request, $activityId)
    {
        $user = $request->user();

        $activity = LearningActivity::where('id', $activityId)
            ->where('user_id', $user->id)
            ->whereIn('action_type', ['prescribed_task', 'action_plan_assigned'])
            ->firstOrFail();

        $data = $request->validate([
            'student_note' => 'nullable|string|max:500',
        ]);

        $meta = is_array($activity->meta) ? $activity->meta : [];
        $meta['manual_completed'] = true;
        $meta['completed_at'] = now('Asia/Tehran')->toIso8601String();
        if (!empty($data['student_note'])) {
            $meta['student_note'] = trim($data['student_note']);
        }

        $activity->meta = $meta;
        $activity->save();

        LearningActivity::create([
            'user_id'     => $user->id,
            'product_id'  => $activity->product_id,
            'action_type' => 'completed_prescribed_task',
            'description' => 'تکمیل تکلیف تجویزشده توسط دانشجو: ' . ($meta['note'] ?? $activity->description),
            'meta'        => [
                'task_id'      => $activity->id,
                'student_note' => $meta['student_note'] ?? null,
            ],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'انجام تکلیف با موفقیت در پرونده رشد شما ثبت شد.',
        ]);
    }
}
