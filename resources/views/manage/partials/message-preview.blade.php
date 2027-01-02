{{-- The preview in the window "Send message" (Support\EventMessage::preview()): how many get it, and the
     message as the first of them gets it, by each channel chosen. --}}
<div class="d-grid gap-3 small" style="grid-template-columns: minmax(0, 1fr);">
    @if ($test)
        <div class="fw-semibold">Only you, as a test. After it, this window stays open to send it to the others.</div>
    @else
    <div>
        <span class="fw-semibold">{{ $people }} {{ \Illuminate\Support\Str::plural('person', $people) }}</span>
        <span class="text-body-secondary">(who registered, not their guests) · {{ $email }} with an email · {{ $phone }} with a mobile</span>
    </div>
    @endif
    @if (! $shown)
        <p class="text-body-secondary mb-0">Write your message, and it shows here as people get it.</p>
    @else
        <div class="text-body-secondary">As {{ $name ?: 'the first of them' }} gets it:</div>
    @endif
    @isset($shown['email'])
        <div class="border rounded-3 overflow-hidden">
            <div class="px-3 py-2 bg-body-tertiary border-bottom"><i class="fas fa-fw fa-envelope text-body-secondary"></i> <span class="text-body-secondary">Email:</span> <span class="fw-semibold">{{ $shown['email']['subject'] }}</span></div>
            {{-- The email as sent, apart from the page's styles; no script in it runs. --}}
            <iframe title="Email preview" sandbox srcdoc="{{ $shown['email']['html'] }}" style="width:100%;height:420px;border:0;background:#f4f5f7;"></iframe>
        </div>
    @endisset
    @isset($shown['whatsapp'])
        <div class="border rounded-3 overflow-hidden">
            <div class="px-3 py-2 bg-body-tertiary border-bottom"><i class="fab fa-fw fa-whatsapp text-success"></i> <span class="text-body-secondary">WhatsApp</span></div>
            <div class="p-3">
                {{-- Escaped by notifications, with its bold and italic (Renderer::formatted()). --}}
                <div class="bg-success-subtle rounded-3 p-3" style="max-width: 26rem; overflow-wrap: anywhere;">{!! $shown['whatsapp']['html'] !!}</div>
            </div>
        </div>
    @endisset
</div>
