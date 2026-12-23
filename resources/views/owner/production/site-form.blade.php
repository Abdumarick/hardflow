@php
    $formKey = 'site-'.($site?->id ?? 'new');
    $value = fn ($key, $fallback = null) => old('form') === $formKey ? old($key) : ($site?->{$key} ?? $fallback);
@endphp
<form method="POST" action="{{ $site ? route('owner.production.sites.update', $site) : route('owner.production.sites.store') }}"
      class="mt-4 grid gap-3 text-sm font-semibold text-slate-700 sm:grid-cols-2">
    @csrf
    @if($site) @method('PUT') @endif
    <input type="hidden" name="branch_id" value="{{ $branch->id }}">
    <input type="hidden" name="form" value="{{ $formKey }}">
    <label>{{ __('production.name') }}
        <input name="name" value="{{ $value('name') }}" required maxlength="120" placeholder="{{ __('production.site_example') }}" class="{{ $field }}">
    </label>
    <label>{{ __('production.code') }}
        <input name="code" value="{{ $value('code') }}" required maxlength="32" pattern="[A-Za-z0-9_\-]+" placeholder="MBG-01" class="{{ $field }} uppercase">
    </label>
    <label>{{ __('production.location') }}
        <input name="location" value="{{ $value('location') }}" maxlength="255" class="{{ $field }}">
    </label>
    <label>{{ __('production.supervisor') }}
        <select name="supervisor_id" class="{{ $field }}">
            <option value="">{{ __('production.unassigned') }}</option>
            @foreach($staff as $person)
                <option value="{{ $person->id }}" @selected($value('supervisor_id') == $person->id)>{{ $person->name }}</option>
            @endforeach
        </select>
    </label>
    <label>{{ __('production.curing') }}
        <input type="number" name="curing_days" min="1" max="365" required value="{{ $value('curing_days', 3) }}" class="{{ $field }}">
    </label>
    <label>{{ __('production.status') }}
        <select name="is_active" class="{{ $field }}">
            <option value="1" @selected($value('is_active', true))>{{ __('production.active') }}</option>
            <option value="0" @selected(!$value('is_active', true))>{{ __('production.inactive') }}</option>
        </select>
    </label>
    <div class="flex flex-wrap items-center gap-2 sm:col-span-2">
        <button class="{{ $primary }}">{{ __('production.save') }}</button>
        <button type="button" @click="$el.closest('details').open = false" class="px-3 py-2">{{ __('production.close') }}</button>
    </div>
</form>
