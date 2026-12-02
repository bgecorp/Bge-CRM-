<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\StoreApplicationFile;
use App\Services\Assistant\ClaudeClient;
use App\Services\MessengerBot\StoreApplications;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;

/** The Applications page: free-trial applicants, Claude's check, and the owner's decision. */
class StoreApplicationController extends Controller
{
    public function __construct(private StoreApplications $applications) {}

    public function index(Request $request)
    {
        $list = StoreApplication::query()
            ->with(['files:id,store_application_id,kind', 'reviewer:id,name'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(300)
            ->get();

        return [
            'applications' => $list,
            'counts' => StoreApplication::groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status'),
        ];
    }

    public function show(StoreApplication $application)
    {
        return $this->full($application);
    }

    /** Staff type in an application (for example one sent by text or in person). */
    public function store(Request $request)
    {
        $cfg = config('messenger_bot.photo_check');
        $image = fn (string $key) => [
            "$key.media_type" => ['required', Rule::in(['image/jpeg', 'image/png', 'image/webp'])],
            "$key.data" => ['required', 'string', 'max:'.$cfg['max_image_chars'], 'regex:/^[A-Za-z0-9+\/]+=*$/'],
        ];
        $data = $request->validate(array_merge([
            'store_name' => ['required', 'string', 'max:255'],
            'owner_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'messenger_url' => ['nullable', 'url', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'store_photos' => ['required', 'array', 'min:1', 'max:'.$cfg['max_store_photos']],
            'permit' => ['nullable', 'array'],
        ], $image('store_photos.*'), $request->filled('permit') ? $image('permit') : []));

        $details = collect($data)->except(['store_photos', 'permit'])->all();
        $application = $this->applications->create($details, $data['store_photos'], $data['permit'] ?? null);

        return response()->json($this->full($application), 201);
    }

    public function check(StoreApplication $application)
    {
        try {
            $this->applications->check($application->load('files'), $this->client());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return $this->full($application);
    }

    public function decide(Request $request, StoreApplication $application)
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'category' => ['required_if:decision,approve', 'nullable', Rule::in(Store::CATEGORIES)],
            'review_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $data['decision'] === 'approve'
                ? $this->applications->approve($application, $data['category'], $data['review_notes'] ?? null, $request->user()->id)
                : $this->applications->reject($application, $data['review_notes'] ?? null, $request->user()->id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $this->full($application);
    }

    public function destroy(StoreApplication $application)
    {
        $this->applications->delete($application);

        return response()->noContent();
    }

    /** A photo or permit. Signed-in super admins only; these can show personal details. */
    public function file(StoreApplication $application, StoreApplicationFile $file)
    {
        abort_unless($file->store_application_id === $application->id && Storage::disk('local')->exists($file->path), 404);

        return response(Storage::disk('local')->get($file->path), 200, [
            'Content-Type' => $file->media_type,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function full(StoreApplication $application): StoreApplication
    {
        return $application->fresh()->load(['files:id,store_application_id,kind', 'reviewer:id,name', 'store:id,name']);
    }

    private function client(): object
    {
        // Tests bind a fake client here.
        if (app()->bound('messenger_bot.client')) {
            return app('messenger_bot.client');
        }
        $key = config('assistant.api_key');
        if (! $key) {
            throw new RuntimeException('The Claude API key is not set. Put ANTHROPIC_API_KEY=... in backend/.env, then restart the server.');
        }

        return new ClaudeClient($key);
    }
}
