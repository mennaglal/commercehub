@extends('web.nexus.page')
@section('title', 'Create account')
@section('page', 'register')
@section('content')
<div id="nx-app" data-page="register" >
    <div class="nx-empty" role="status"><div class="spinner-border" aria-hidden="true"></div><p class="mt-3">{{ app()->getLocale() === 'ar' ? 'جاري تحميل المحتوى...' : 'Loading...' }}</p></div>
</div>
@endsection
