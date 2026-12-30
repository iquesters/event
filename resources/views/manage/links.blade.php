{{-- A part of the record component "event.details": the event's other pages in a few menus (EventMenus), each in a new tab. --}}
<div class="d-flex flex-wrap gap-2">
    @foreach (\Iquesters\Event\Support\EventMenus::of($event) as $name => $items)
        <div class="dropdown">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-fw fa-{{ \Iquesters\Event\Support\EventMenus::ICONS[$name] }} text-primary" aria-hidden="true"></i> {{ $name }}</button>
            <ul class="dropdown-menu small">
                @foreach ($items as $item)
                    <li>
                        @isset ($item['copy'])
                            <button type="button" class="dropdown-item py-2" data-url="{{ $item['url'] }}" data-copied="{{ $item['copy'] }}" onclick="navigator.clipboard.writeText(this.dataset.url).then(() => window.showSnackbar?.(this.dataset.copied, 'success'))"><i class="fas fa-fw fa-{{ $item['icon'] }} me-1"></i> {{ $item['label'] }}</button>
                        @else
                            <a href="{{ $item['url'] }}" target="_blank" rel="noopener" class="dropdown-item py-2"><i class="fas fa-fw fa-{{ $item['icon'] }} me-1"></i> {{ $item['label'] }}</a>
                        @endisset
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach
</div>
