@extends('layouts.app')
@section('title', 'Advance invoice history')
@section('main_content')
@include('layouts.partials.workspace_theme')
<div class="content-body gtms-workspace default-height">
<div class="container-fluid py-4">
    <h4>Advance invoices · {{ $label }} · {{ $number }}</h4>
    @if(session('warning'))<div class="alert alert-warning">{{ session('warning') }}</div>@endif
    @if($canWrite && $record->paid_amount > 0 && in_array($record->payment_status,['partial','paid']))
        <a class="btn btn-primary mb-3" href="{{ route('advance.create',$params) }}">Create Advance Invoice</a>
    @endif
    @include('advance.rows',['manage'=>true])
</div>
</div>
@endsection
