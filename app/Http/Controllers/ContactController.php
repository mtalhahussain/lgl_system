<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Support\ListQuery;
use Illuminate\Http\Request;

/** Phone book: anyone's number (relatives, AC repair, vendors…). Private contacts stay with their creator. */
class ContactController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $list = ListQuery::for(Contact::visibleTo($user)->with('creator:id,name'), $request)
            ->search(['name', 'phone', 'alt_phone', 'company', 'notes'])
            ->filter('group', fn ($query, $group) => $query->where('group', $group), $this->groups($user))
            ->filter('visibility', fn ($query, $value) => $query->where('is_private', $value === 'private'), ['private', 'shared'])
            ->sorts(['name' => 'name', 'added' => 'created_at'], 'name');
        if ($list->wantsCsv()) {
            return $list->csv('contacts', ['Name' => fn ($c) => $c->name, 'Phone' => fn ($c) => $c->phone, 'Other phone' => fn ($c) => $c->alt_phone,
                'Group' => fn ($c) => $c->group, 'Company / role' => fn ($c) => $c->company, 'Notes' => fn ($c) => $c->notes,
                'Visibility' => fn ($c) => $c->is_private ? 'Only me' : 'Shared']);
        }
        $counts = $list->counts(['private' => 'contacts.is_private = 1']);
        $kpis = [['label' => 'Contacts', 'value' => $counts['total'], 'icon' => 'fa-address-book'],
            ['label' => 'Shared', 'value' => $counts['total'] - $counts['private'], 'icon' => 'fa-users'],
            ['label' => 'Only me', 'value' => $counts['private'], 'icon' => 'fa-lock']];
        $filters = [['name' => 'group', 'label' => 'Group', 'options' => array_combine($this->groups($user), $this->groups($user)) ?: []],
            ['name' => 'visibility', 'label' => 'Visibility', 'options' => ['shared' => 'Shared', 'private' => 'Only me']]];

        return view('contacts.index', ['contacts' => $list->paginate(25), 'kpis' => $kpis, 'filters' => $filters]);
    }

    public function create(Request $request)
    {
        return view('contacts.form', ['contact' => null, 'groups' => $this->suggestions($request)]);
    }

    public function store(Request $request)
    {
        $contact = new Contact($this->validated($request));
        $contact->created_by = $request->user()->id;
        $contact->save();
        $this->audit($request, 'contact.created', $contact);

        return redirect()->route('contacts.index')->with('success', "{$contact->name} saved to contacts.");
    }

    public function edit(Request $request, Contact $contact)
    {
        $this->authorizeVisible($request, $contact);

        return view('contacts.form', ['contact' => $contact, 'groups' => $this->suggestions($request)]);
    }

    public function update(Request $request, Contact $contact)
    {
        $this->authorizeVisible($request, $contact);
        $data = $this->validated($request);
        // Only the creator decides whether a contact is private.
        if ((int) $contact->created_by !== (int) $request->user()->id) {
            unset($data['is_private']);
        }
        $contact->update($data);
        $this->audit($request, 'contact.updated', $contact);

        return redirect()->route('contacts.index')->with('success', "{$contact->name} updated.");
    }

    public function destroy(Request $request, Contact $contact)
    {
        $this->authorizeVisible($request, $contact);
        $this->audit($request, 'contact.deleted', $contact);
        $contact->delete();

        return redirect()->route('contacts.index')->with('success', "{$contact->name} removed from contacts.");
    }

    private function validated(Request $request): array
    {
        // Spaces, dashes and brackets are dropped; numbers keep leading zeros and an optional leading +.
        $clean = fn ($value) => $value === null ? null : preg_replace('/[\s()\-.]/', '', (string) $value);
        $request->merge(['phone' => $clean($request->input('phone')), 'alt_phone' => $clean($request->input('alt_phone'))]);
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'phone' => ['required', 'regex:/^\+?[0-9]{5,19}$/D'],
            'alt_phone' => ['nullable', 'regex:/^\+?[0-9]{5,19}$/D'],
            'group' => 'nullable|string|max:60',
            'company' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:1000',
            'is_private' => 'sometimes|boolean',
        ], ['phone.regex' => 'Enter digits only, with an optional leading +.', 'alt_phone.regex' => 'Enter digits only, with an optional leading +.']);
        $data['is_private'] = $request->boolean('is_private');
        $data['group'] = isset($data['group']) ? trim($data['group']) ?: null : null;

        return $data;
    }

    /** Another person's private contact does not exist for this user. */
    private function authorizeVisible(Request $request, Contact $contact): void
    {
        abort_unless($contact->isVisibleTo($request->user()), 404);
    }

    /** @return array<int, string> */
    private function groups($user): array
    {
        return Contact::visibleTo($user)->whereNotNull('group')->distinct()->orderBy('group')->pluck('group')->all();
    }

    /** @return array<int, string> */
    private function suggestions(Request $request): array
    {
        return collect(Contact::GROUPS)->merge($this->groups($request->user()))->unique()->values()->all();
    }

    private function audit(Request $request, string $action, Contact $contact): void
    {
        AuditLog::create(['actor_id' => $request->user()->id, 'action' => $action, 'subject_type' => 'contact', 'subject_id' => $contact->id,
            // A private contact's details are not copied into the shared audit log.
            'changes' => $contact->is_private ? ['private' => true] : ['name' => $contact->name, 'private' => false], 'created_at' => now()]);
    }
}
