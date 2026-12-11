{!! $brand->name !!}

{!! $title !!}

@foreach ($paragraphs as $paragraph)
{!! $paragraph !!}

@endforeach
@if ($action)
{!! $action['label'] !!}: {!! $action['url'] !!}

@endif
@if ($note)
{!! $note !!}

@endif
--
@if (! $brand->platform)
{!! $brand->name !!} usa o BarberVix.
@endif
BarberVix · Vixforge Softwares. E-mail automático; não é preciso responder.
