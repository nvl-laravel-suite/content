<section
    data-content-block="{{ $block['id'] ?? '' }}"
    data-content-definition="{{ $block['definitionKey'] ?? '' }}"
    @if (($block['key'] ?? null) !== null) data-content-key="{{ $block['key'] }}" @endif
>
    @foreach ($block['values'] ?? [] as $name => $value)
        @php
            $fieldType = is_array($block['fieldTypes'] ?? null) ? ($block['fieldTypes'][$name] ?? null) : null;
        @endphp
        @if ($fieldType === 'rich_text' && is_array($value) && isset($value['html']) && is_string($value['html']))
            <div data-content-field="{{ $name }}">{!! $value['html'] !!}</div>
        @elseif (is_bool($value))
            <span data-content-field="{{ $name }}">{{ $value ? '1' : '0' }}</span>
        @elseif (is_scalar($value))
            <span data-content-field="{{ $name }}">{{ $value }}</span>
        @elseif ($value instanceof \BackedEnum)
            <span data-content-field="{{ $name }}">{{ $value->value }}</span>
        @elseif (is_array($value))
            <div data-content-field="{{ $name }}">{{ json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</div>
        @endif
    @endforeach

    @foreach ($block['children'] ?? [] as $child)
        @if (is_array($child) && is_string($child['view'] ?? null) && $child['view'] !== '')
            @include($child['view'], ['block' => $child])
        @endif
    @endforeach
</section>
