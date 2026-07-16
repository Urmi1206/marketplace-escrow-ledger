@extends('errors.layout')

@section('title', 'Page Expired')
@section('code', 'Error 419')
@section('heading', 'Page expired')
@section('message', 'Your session has expired. Refresh the page and try again.')

@section('actions')
    <button type="button" class="btn btn-outline-primary" onclick="window.location.reload()">
        Refresh page
    </button>
@endsection
