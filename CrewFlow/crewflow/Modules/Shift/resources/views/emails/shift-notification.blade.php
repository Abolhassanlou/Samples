{{-- Plain-text mail: {!! !!} for anything that may contain & or quotes, so
     Blade doesn't turn them into HTML entities. --}}
Hi {!! $workerName !!},

{!! $copy['headline'] !!}

@foreach ($copy['lines'] as $line)
{!! $line !!}

@endforeach
Shift:    {!! $shift->title !!}
When:     {!! $when !!}
@if ($shift->location_type === 'meeting_point' && $shift->meeting_address)
Meeting:  {!! $shift->meeting_address !!}@if ($shift->meeting_at), {!! \Carbon\Carbon::parse($shift->meeting_at)->format('H:i') !!}@endif

@endif
@if ($shift->location_address)
Where:    {!! $shift->location_address !!}
@endif
@if ($shift->client_contact_name || $shift->internal_contact_name)
Contact:  {!! $shift->internal_contact_name ?: $shift->client_contact_name !!}@if ($shift->internal_contact_phone || $shift->client_contact_phone) ({!! $shift->internal_contact_phone ?: $shift->client_contact_phone !!})@endif

@endif
@if (! empty($copy['action']))

{!! $copy['action'] !!}: {!! $portalUrl !!}
@endif

— {!! $companyName !!}
