<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<style>
  body {
    font-family: DejaVu Sans, sans-serif;
    font-size: 11px;
    color: #1e293b;
    margin: 0;
    padding: 0;
  }
  .header {
    background: #1e293b;
    color: #ffffff;
    padding: 14px 24px;
    border-bottom: 3px solid #c2410c;
  }
  .header-inner {
    display: table;
    width: 100%;
  }
  .header-logo {
    display: table-cell;
    vertical-align: middle;
    width: 160px;
  }
  .header-logo img {
    height: 36px;
    width: auto;
  }
  .header-text {
    display: table-cell;
    vertical-align: middle;
    text-align: right;
  }
  .header-text .subtitle { font-size: 10px; color: #94a3b8; margin-bottom: 2px; }
  .header-text .date     { font-size: 10px; color: #94a3b8; }
  .content { padding: 18px 24px; }
  .section { margin-bottom: 18px; }
  .section-title {
    font-size: 11px;
    font-weight: bold;
    text-transform: uppercase;
    letter-spacing: 1px;
    color: #c2410c;
    border-bottom: 1px solid #e2e8f0;
    padding-bottom: 3px;
    margin-bottom: 8px;
  }
  .row { margin-bottom: 3px; }
  .label { color: #64748b; }
  .item { margin-bottom: 10px; padding-left: 10px; }
  .item-title { font-weight: bold; margin-bottom: 3px; }
  .not-included { font-size: 9.5px; color: #475569; }
  .note { margin-bottom: 8px; color: #475569; font-style: italic; }
  .page-break { page-break-before: always; }
  .disclaimer {
    font-size: 8.5px;
    color: #94a3b8;
    border-top: 1px solid #e2e8f0;
    padding-top: 8px;
    margin-top: 20px;
    text-align: center;
  }
</style>
</head>
<body>

{{-- Un document par langue (français, puis anglais), construits par App\Services\AccountExportPdf à partir de la structure du JSON :
     aucun champ n'est écrit ici. --}}
@foreach($documents as $document)
<div @class(['page-break' => ! $loop->first])>

<div class="header">
  <div class="header-inner">
    <div class="header-logo">
      <img src="data:image/png;base64,{{ $logoBase64 }}" alt="Office des Coffres">
    </div>
    <div class="header-text">
      <div class="subtitle">{{ $document['subtitle'] }}</div>
      <div class="date">{{ $document['generated'] }}</div>
    </div>
  </div>
</div>

<div class="content">

  @foreach($document['sections'] as $section)
  <div class="section">
    <div class="section-title">{{ $section['title'] }}</div>
    @if($section['note'] !== null)
    <div class="row note">{{ $section['note'] }}</div>
    @endif
    @forelse($section['items'] as $item)
    <div class="item">
      @if($item['title'] !== null)
      <div class="item-title">▸ {{ $item['title'] }}</div>
      @endif
      @foreach($item['rows'] as $row)
      <div class="row"><span class="label">{{ $row['label'] }}{{ $document['locale'] === 'fr' ? ' :' : ':' }}</span>
        @foreach($row['lines'] as $line)
          {{ $line }}@if(! $loop->last)<br>@endif
        @endforeach
      </div>
      @endforeach
    </div>
    @empty
    <div class="row">{{ $section['empty'] }}</div>
    @endforelse
  </div>
  @endforeach

  <div class="section">
    <div class="section-title">{{ $document['notIncludedTitle'] }}</div>
    <div class="not-included">
      @foreach($document['notIncluded'] as $text)
      <div class="row" @if(! $loop->first) style="margin-top: 5px;" @endif>{{ $text }}</div>
      @endforeach
    </div>
  </div>

  <div class="disclaimer">{{ $document['disclaimer'] }}</div>

</div>
</div>
@endforeach

</body>
</html>
