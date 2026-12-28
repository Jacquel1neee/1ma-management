@props([
    'label',
    'zh',
    'icon',
    'value' => '—',
    'caption' => 'Awaiting data',
    'captionZh' => '等待数据',
])

<article class="dashboard-stat-card">

    <div class="stat-icon">
        <x-management.icon :name="$icon" />
    </div>

    <span class="stat-label"
          data-en="{{ $label }}"
          data-zh="{{ $zh }}">
        {{ $label }}
    </span>

    <strong class="stat-value">
        {{ $value }}
    </strong>

    <small class="stat-caption"
           data-en="{{ $caption }}"
           data-zh="{{ $captionZh }}">
        {{ $caption }}
    </small>

</article>
