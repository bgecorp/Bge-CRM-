<?php

namespace App\Services\MessengerBot;

use App\Models\Store;
use App\Models\StoreApplication;
use App\Models\StoreApplicationFile;
use App\Services\TrialCheckIns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Creates, checks and decides free-trial applications. Used by the Applications page
 * now and by the Messenger connection later, so both follow the same rules.
 */
class StoreApplications
{
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(private BotInstructions $instructions, private PhotoCheck $photoCheck) {}

    /**
     * @param  array<int, array{media_type: string, data: string}>  $storePhotos  base64 images
     * @param  array{media_type: string, data: string}|null  $permit
     */
    public function create(array $details, array $storePhotos, ?array $permit, string $source = 'manual'): StoreApplication
    {
        return DB::transaction(function () use ($details, $storePhotos, $permit, $source) {
            $application = StoreApplication::create($details + ['source' => $source, 'status' => 'new']);
            foreach ($storePhotos as $photo) {
                $this->addFile($application, 'store_photo', $photo);
            }
            if ($permit) {
                $this->addFile($application, 'permit', $permit);
            }

            return $application;
        });
    }

    public function addFile(StoreApplication $application, string $kind, array $image): StoreApplicationFile
    {
        $bytes = base64_decode($image['data'], true);
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('A picture could not be read.');
        }
        $path = "applications/{$application->id}/".Str::random(24).'.'.self::EXTENSIONS[$image['media_type']];
        Storage::disk('local')->put($path, $bytes);

        return $application->files()->create(['kind' => $kind, 'path' => $path, 'media_type' => $image['media_type']]);
    }

    /** Runs Claude's photo and permit check with the saved instructions and stores the result. */
    public function check(StoreApplication $application, object $client): StoreApplication
    {
        $load = fn (StoreApplicationFile $f) => ['media_type' => $f->media_type, 'data' => base64_encode(Storage::disk('local')->get($f->path))];
        $photos = $application->files->where('kind', 'store_photo')->map($load)->values()->all();
        $permit = $application->files->firstWhere('kind', 'permit');

        if ($photos === []) {
            $application->update(['check' => null, 'checked_at' => null, 'check_error' => 'There are no store photos to check.']);

            return $application;
        }

        try {
            $result = $this->photoCheck->run($client, $this->instructions->current(), $photos, $permit ? $load($permit) : null);
            $application->update(['check' => $result, 'checked_at' => now(), 'check_error' => null]);
        } catch (RuntimeException $e) {
            $application->update(['check_error' => mb_substr($e->getMessage(), 0, 500)]);
        }

        return $application;
    }

    /** Approving creates the customer as a prospect with the store type the person chose. */
    public function approve(StoreApplication $application, string $category, ?string $notes, int $userId): StoreApplication
    {
        if ($application->status === 'approved') {
            throw new RuntimeException('This application is already approved.');
        }

        return DB::transaction(function () use ($application, $category, $notes, $userId) {
            $store = Store::create([
                'name' => $application->store_name,
                'contact_person' => $application->owner_name,
                'phone' => $application->phone,
                'address' => $application->address ? mb_substr($application->address, 0, 255) : null,
                'messenger_url' => $application->messenger_url,
                'category' => $category,
                'status' => 'prospect',
                'notes' => "Free-trial application #{$application->id}.".($notes ? " {$notes}" : ''),
            ]);
            $application->update([
                'status' => 'approved', 'category' => $category, 'review_notes' => $notes,
                'reviewed_by' => $userId, 'reviewed_at' => now(), 'store_id' => $store->id,
            ]);
            // The reminder to ask, some days after the form, how the free packs are selling.
            app(TrialCheckIns::class)->sync($application);

            return $application;
        });
    }

    public function reject(StoreApplication $application, ?string $notes, int $userId): StoreApplication
    {
        if ($application->status === 'approved') {
            throw new RuntimeException('This application is already approved. Change the customer record instead.');
        }
        $application->update(['status' => 'rejected', 'review_notes' => $notes, 'reviewed_by' => $userId, 'reviewed_at' => now()]);

        return $application;
    }

    /** Removes the application and its pictures. An approved customer record stays. */
    public function delete(StoreApplication $application): void
    {
        Storage::disk('local')->deleteDirectory("applications/{$application->id}");
        $application->delete();
    }
}
