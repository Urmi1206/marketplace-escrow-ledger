@if (session('success'))
    <x-alert type="success" :message="session('success')" class="mb-3" />
@endif

@if (session('error'))
    <x-alert type="danger" :message="session('error')" class="mb-3" />
@endif

@if (session('status'))
    <x-alert type="info" :message="session('status')" class="mb-3" />
@endif

@if ($errors->any())
    <x-alert type="danger" title="Please fix the following errors" class="mb-3">
        <ul class="mb-0 ps-3">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </x-alert>
@endif
