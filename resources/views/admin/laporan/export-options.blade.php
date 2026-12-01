<div class="d-inline-flex flex-wrap align-items-center mr-2" role="group" aria-label="Ekspor {{ $label }}">
    <span class="small text-muted mr-2 mb-2">{{ $label }}</span>
    <a class="btn btn-outline-success mr-2 mb-2" href="{{ route($name, ['format' => 'xlsx'] + $filters) }}">
        <i class="fas fa-file-excel mr-1" aria-hidden="true"></i> Excel
    </a>
    <a class="btn btn-outline-danger mr-2 mb-2" href="{{ route($name, ['format' => 'pdf'] + $filters) }}">
        <i class="fas fa-file-pdf mr-1" aria-hidden="true"></i> PDF
    </a>
</div>
