@extends('userinterface::layouts.app')

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Crew']))

@section('content')
{{-- The crew link opened with another account, or after the event. --}}
<div class="mx-auto" style="max-width: 640px;">
    <div class="alert alert-info mb-0">{{ $text }}</div>
</div>
@endsection
