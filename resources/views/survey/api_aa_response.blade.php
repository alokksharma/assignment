<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Audience-Align Survey Sync Status</title>

  <style>
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      font-family: Arial, sans-serif;
      background: #f4f7fb;
      color: #1f2937;
    }
    .card {
      width: 100%;
      max-width: 600px;
      margin: 20px;
      padding: 32px;
      background: #fff;
      border-radius: 16px;
      box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08);
      text-align: center;
    }
    .icon {
      width: 64px;
      height: 64px;
      margin: 0 auto 18px;
      display: flex;
      align-items: center;
      justify-content: center;
      border-radius: 50%;
      background: #dcfce7;
      color: #16a34a;
      font-size: 32px;
      font-weight: bold;
    }
    h1 { margin: 0 0 10px; font-size: 25px; }
    .message { margin-bottom: 24px; color: #6b7280; line-height: 1.6; }
    .stats {
      display: grid;
      grid-template-columns: repeat(3, minmax(0, 1fr));
      gap: 12px;
      margin-bottom: 22px;
    }
    .stat {
      padding: 16px 12px;
      border-radius: 12px;
      background: #f8fafc;
      border: 1px solid #e5e7eb;
    }
    .stat-value {
      display: block;
      margin-bottom: 4px;
      font-size: 26px;
      font-weight: 700;
      color: #2563eb;
    }
    .stat-label { color: #6b7280; font-size: 13px; }
    .dashboard-btn {
      display: inline-block;
      width: 100%;
      padding: 12px 18px;
      border: none;
      border-radius: 10px;
      background: #2563eb;
      color: #fff;
      text-decoration: none;
      font-size: 15px;
      font-weight: 600;
      cursor: pointer;
      transition: background 0.2s ease;
    }
    .dashboard-btn:hover { background: #1d4ed8; }
    .nav-row {
      margin-top: 14px;
      display: flex;
      gap: 10px;
      align-items: center;
      justify-content: center;
      flex-wrap: wrap;
    }
    .secondary { background: #e5e7eb; color: #111827; }
    .secondary:hover { background: #d1d5db; }
    .next-btn { background: #16a34a; }
    .next-btn:hover { background: #15803d; }
    .auto-btn { background: #0f766e; }
    .auto-btn:hover { background: #115e59; }
    .progress-wrap {
      margin-bottom: 16px;
      text-align: left;
    }
    .progress-bar-bg {
      width: 100%;
      height: 10px;
      background: #e5e7eb;
      border-radius: 999px;
      overflow: hidden;
    }
    .progress-bar-fill {
      height: 100%;
      background: #16a34a;
      transition: width 0.3s ease;
    }
    .loader-overlay {
      display: none;
      position: fixed;
      inset: 0;
      z-index: 9999;
      align-items: center;
      justify-content: center;
      flex-direction: column;
      background: rgba(255, 255, 255, 0.92);
    }
    .loader-overlay.active { display: flex; }
    .spinner {
      width: 48px;
      height: 48px;
      border: 5px solid #e5e7eb;
      border-top-color: #2563eb;
      border-radius: 50%;
      animation: spin 0.8s linear infinite;
    }
    .loader-text {
      margin-top: 16px;
      color: #374151;
      font-size: 16px;
      font-weight: 600;
    }
    @keyframes spin { to { transform: rotate(360deg); } }
    @media (max-width: 520px) {
      .card { padding: 24px 18px; }
      .stats { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>
  <div id="loader" class="loader-overlay">
    <div class="spinner"></div>
    <div class="loader-text" id="loaderText">Syncing Audience-Align data, please wait...</div>
  </div>

  @php
    $currentPage = $paginator->currentPage();
    $lastPage = max(1, $paginator->lastPage());
    $percent = (int) round(($currentPage / $lastPage) * 100);
    $nextPageUrl = $paginator->nextPageUrl();
  @endphp

  <div class="card">
    <div class="icon">✓</div>
    <h1>Audience-Align Sync Status</h1>
    <p class="message">{{ $content ?? 'Sync completed.' }}</p>

    <div class="stats">
      <div class="stat">
        <span class="stat-value">{{ $syncedOnPage ?? 0 }}</span>
        <span class="stat-label">Synced This Page</span>
      </div>
      <div class="stat">
        <span class="stat-value">{{ $updatedCount ?? 0 }}</span>
        <span class="stat-label">Total Updated / Live</span>
      </div>
      <div class="stat">
        <span class="stat-value">{{ $requestCount ?? 0 }}</span>
        <span class="stat-label">Total API Records</span>
      </div>
    </div>

    <div class="progress-wrap">
      <div style="display:flex;justify-content:space-between;font-size:13px;color:#4b5563;margin-bottom:6px;">
        <span>Page {{ $currentPage }} of {{ $lastPage }}</span>
        <span>{{ $percent }}%</span>
      </div>
      <div class="progress-bar-bg">
        <div class="progress-bar-fill" style="width: {{ $percent }}%;"></div>
      </div>
    </div>

    @if($paginator->hasMorePages() && $nextPageUrl)
      <div class="nav-row">
        <a href="{{ $nextPageUrl }}" class="dashboard-btn next-btn" id="nextPageBtn">
          Load Next Page ({{ $currentPage + 1 }} / {{ $lastPage }})
        </a>
        <a href="{{ $nextPageUrl . (str_contains($nextPageUrl, '?') ? '&' : '?') . 'auto=1' }}"
           class="dashboard-btn auto-btn" id="autoSyncBtn">
          Auto-Sync Remaining Pages
        </a>
      </div>
    @else
      <p><strong>All {{ $lastPage }} page(s) processed.</strong></p>
    @endif

    <div class="nav-row">
      <a href="{{ route('surveys') }}" class="dashboard-btn">View Surveys</a>
      <a href="{{ route('dashboard') }}" class="dashboard-btn secondary">Return to Dashboard</a>
    </div>
  </div>

  <script>
    document.addEventListener('DOMContentLoaded', function () {
      const loader = document.getElementById('loader');
      const loaderText = document.getElementById('loaderText');
      const nextBtn = document.getElementById('nextPageBtn');
      const autoBtn = document.getElementById('autoSyncBtn');

      if (nextBtn) {
        nextBtn.addEventListener('click', function () {
          loader.classList.add('active');
        });
      }

      if (autoBtn) {
        autoBtn.addEventListener('click', function () {
          loaderText.textContent = 'Auto-syncing next page ({{ $currentPage + 1 }} of {{ $lastPage }})...';
          loader.classList.add('active');
        });
      }

      @if(request()->boolean('auto') && $paginator->hasMorePages() && $nextPageUrl)
        loaderText.textContent = 'Auto-syncing page {{ $currentPage + 1 }} of {{ $lastPage }}...';
        loader.classList.add('active');
        window.location.href = @json($nextPageUrl . (str_contains($nextPageUrl, '?') ? '&' : '?') . 'auto=1');
      @endif
    });
  </script>
</body>
</html>
