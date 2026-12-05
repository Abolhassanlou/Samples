<?php

namespace Modules\Shift\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Traits\ApiResponse;
use Modules\Shift\Models\Assignment;
use Modules\Shift\Models\Event;
use Modules\Shift\Models\EventFile;

/**
 * Files of an event — instructions, photos, a plan of the place. Anyone who runs the event
 * (shifts.dispatch) sees them all; a worker only once their place on one of its shifts is
 * confirmed (an applicant does not). Adding and removing needs shifts.create (see routes).
 */
class EventFileController extends Controller
{
    use ApiResponse;

    private const MAX_FILES = 20;

    public function index(Request $request, Event $event)
    {
        $this->authorizeView($request, $event);

        return $this->success($event->files()->orderBy('id')->get()->map(fn (EventFile $f) => $this->present($f))->values());
    }

    public function store(Request $request, Event $event)
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx,txt'],
            // What workers read in their list ("Anfahrtsplan", "Parking info" …). Left empty = the file's own name.
            'name' => ['nullable', 'string', 'max:120'],
        ]);

        if ($event->files()->count() >= self::MAX_FILES) {
            return $this->error('An event can have at most '.self::MAX_FILES.' files. Remove one first.', 422);
        }

        $upload = $request->file('file');

        $file = EventFile::create([
            'event_id' => $event->id,
            'name' => $this->cleanName($request->input('name')) ?: mb_substr(pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME), 0, 120),
            'path' => $upload->store('event-files', 'local'),
            'mime' => $upload->getMimeType(),
            'size' => $upload->getSize(),
            'uploaded_by' => $request->user()->id,
        ]);

        return $this->success($this->present($file), 'File added', 201);
    }

    /** Gives a file another name (the title the workers see). Needs shifts.create (see routes). */
    public function update(Request $request, Event $event, EventFile $file)
    {
        abort_unless($file->event_id === $event->id, 404);

        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $name = $this->cleanName($data['name']);
        if ($name === '') {
            return $this->error('The name cannot be empty.', 422);
        }

        $file->update(['name' => $name]);

        return $this->success($this->present($file), 'File renamed');
    }

    public function download(Request $request, Event $event, EventFile $file)
    {
        abort_unless($file->event_id === $event->id, 404);
        $this->authorizeView($request, $event);
        abort_unless(Storage::disk('local')->exists($file->path), 404);

        // The title has no extension of its own ("Anfahrtsplan"), so the saved file gets the real one back.
        $extension = pathinfo($file->path, PATHINFO_EXTENSION);
        $saveAs = $extension && strtolower(pathinfo($file->name, PATHINFO_EXTENSION)) !== strtolower($extension)
            ? $file->name.'.'.$extension
            : $file->name;

        return Storage::disk('local')->download($file->path, $saveAs);
    }

    public function destroy(Event $event, EventFile $file)
    {
        abort_unless($file->event_id === $event->id, 404);

        $file->delete();

        return $this->success(null, 'File removed');
    }

    private function cleanName(?string $name): string
    {
        // One line, no slashes: it becomes a download name.
        return trim(str_replace(['/', '\\', "\r", "\n"], ' ', (string) $name));
    }

    private function authorizeView(Request $request, Event $event): void
    {
        $user = $request->user();

        if ($user->can('shifts.dispatch')) {
            return;
        }

        $confirmed = Assignment::where('worker_id', $user->id)
            ->where('status', 'confirmed')
            ->whereHas('shift', fn ($q) => $q->where('event_id', $event->id))
            ->exists();

        abort_unless($confirmed, 404);
    }

    private function present(EventFile $file): array
    {
        return [
            'id' => $file->id,
            'event_id' => $file->event_id,
            'name' => $file->name,
            'extension' => strtolower(pathinfo($file->path, PATHINFO_EXTENSION)),
            'mime' => $file->mime,
            'size' => (int) $file->size,
            'is_image' => str_starts_with((string) $file->mime, 'image/'),
            'created_at' => $file->created_at,
        ];
    }
}
