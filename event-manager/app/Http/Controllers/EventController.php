<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class EventController extends Controller
{
    public function index(Request $request)
    {
        $query = Event::where('status', 'published')
            ->where('start_date', '>=', now())
            ->withCount(['registrations as registrations_count' => function ($q) {
                $q->where('status', '!=', 'cancelled');
            }]);

        // Search
        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%");
            });
        }

        // Category Filter
        if ($request->filled('category')) {
            $query->where('category', $request->input('category'));
        }

        // Location Filter
        if ($request->filled('location')) {
            $location = $request->input('location');
            $query->where('city', 'like', "%{$location}%");
        }

        // Date Filter
        if ($request->filled('date_filter')) {
            switch ($request->input('date_filter')) {
                case 'upcoming':
                    $query->where('start_date', '>=', now());
                    break;
                case 'this_week':
                    $query->whereBetween('start_date', [now(), now()->endOfWeek()]);
                    break;
                case 'this_month':
                    $query->whereBetween('start_date', [now()->startOfMonth(), now()->endOfMonth()]);
                    break;
            }
        }

        // Sort
        $sort = $request->input('sort', 'date_asc');
        switch ($sort) {
            case 'date_desc':
                $query->orderBy('start_date', 'desc');
                break;
            case 'popular':
                $query->orderBy('registrations_count', 'desc');
                break;
            case 'newest':
                $query->orderBy('created_at', 'desc');
                break;
            case 'date_asc':
            default:
                $query->orderBy('start_date', 'asc');
                break;
        }

        $events = $query->paginate(12)->withQueryString();

        return view('events.index', compact('events'));
    }

    public function create()
    {
        $organizers = User::where('role', 'organizer')->orderBy('name')->get();

        return view('events.create', compact('organizers'));
    }

    public function createForOrganizer()
    {
        return view('events.create');
    }

    public function store(Request $request)
    {
        $validated = $this->validateEvent($request, true);

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('events', 'public');
        }

        Event::create($validated);

        return redirect()->route('events.index')->with('success', 'Festival created successfully.');
    }

    public function storeForOrganizer(Request $request)
    {
        $validated = $this->validateEvent($request, false);

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('events', 'public');
        }

        $validated['organizer_id'] = auth()->id();
        Event::create($validated);

        return redirect()->route('organizer.dashboard')->with('success', 'Festival created successfully.');
    }

    public function show(Event $event)
    {
        $event->loadCount(['registrations as registrations_count' => function ($q) {
            $q->where('status', '!=', 'cancelled');
        }, 'registrations as checked_in_count' => function ($q) {
            $q->where('status', 'checked_in');
        }]);

        return view('events.show', compact('event'));
    }

    public function edit(Event $event)
    {
        $organizers = User::where('role', 'organizer')->orderBy('name')->get();

        return view('events.edit', compact('event', 'organizers'));
    }

    public function update(Request $request, Event $event)
    {
        $validated = $this->validateEvent($request, true);

        $this->saveEvent($request, $event, $validated);

        return redirect()->route('events.index')->with('success', 'Festival updated successfully.');
    }

    public function editForOrganizer(Event $event)
    {
        abort_unless($event->getAttribute('organizer_id') === auth()->id(), 403);

        return view('events.edit', compact('event'));
    }

    public function updateForOrganizer(Request $request, Event $event)
    {
        abort_unless($event->getAttribute('organizer_id') === auth()->id(), 403);

        $validated = $this->validateEvent($request, false);
        $this->saveEvent($request, $event, $validated);

        return redirect()->route('organizer.dashboard')->with('success', 'Festival updated successfully.');
    }

    public function destroy(Event $event)
    {
        $this->deleteEvent($event);

        return redirect()->route('events.index')->with('success', 'Festival deleted successfully.');
    }

    public function destroyForOrganizer(Event $event)
    {
        abort_unless($event->getAttribute('organizer_id') === auth()->id(), 403);

        if ($event->registrations()->exists()) {
            return back()->with('error', 'This event cannot be deleted while it has registrations.');
        }

        $this->deleteEvent($event);

        return redirect()->route('organizer.dashboard')->with('success', 'Festival deleted successfully.');
    }

    private function validateEvent(Request $request, bool $includeOrganizer): array
    {
        $registrationCloseRules = ['nullable', 'date', 'before_or_equal:start_date'];
        if ($request->filled('registration_opens_at')) {
            $registrationCloseRules[] = 'after:registration_opens_at';
        }

        $rules = [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'registration_opens_at' => ['nullable', 'date', 'before:start_date'],
            'registration_closes_at' => $registrationCloseRules,
            'location' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'category' => 'nullable|string|max:100',
            'image' => 'nullable|image|max:2048',
            'status' => 'required|in:draft,published,cancelled',
            'max_attendees' => 'nullable|integer|min:1',
            'is_featured' => 'nullable|boolean',
        ];

        if ($includeOrganizer) {
            $rules['organizer_id'] = [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->where('role', 'organizer')),
            ];
        }

        return $request->validate($rules);
    }

    private function saveEvent(Request $request, Event $event, array $validated): void
    {
        if ($request->hasFile('image')) {
            $image = $event->getAttribute('image');
            if ($image) {
                Storage::disk('public')->delete($image);
            }
            $validated['image'] = $request->file('image')->store('events', 'public');
        }

        if ($request->boolean('remove_image')) {
            $image = $event->getAttribute('image');
            if ($image) {
                Storage::disk('public')->delete($image);
            }
            $validated['image'] = null;
        }

        $event->update($validated);
    }

    private function deleteEvent(Event $event): void
    {
        $image = $event->getAttribute('image');
        if ($image) {
            Storage::disk('public')->delete($image);
        }

        $event->delete();
    }
}
