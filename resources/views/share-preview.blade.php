<!doctype html>
<html lang="{{ $language === 'ar-SA' ? 'ar' : 'en' }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#080808">
  <meta name="robots" content="index,follow,max-image-preview:large">
  <title>{{ $socialTitle }}</title>
  <meta name="description" content="{{ $description }}">
  <link rel="canonical" href="{{ $canonicalUrl }}">
  <link rel="icon" href="{{ $brandIconUrl }}" type="image/svg+xml">
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="RAVEN23">
  <meta property="og:title" content="{{ $socialTitle }}">
  <meta property="og:description" content="{{ $description }} · Shared with RAVEN23">
  <meta property="og:url" content="{{ $previewUrl }}">
  <meta property="og:image" content="{{ $imageUrl }}">
  <meta property="og:image:secure_url" content="{{ $imageUrl }}">
  <meta property="og:image:type" content="{{ $imageMime }}">
  <meta property="og:image:alt" content="{{ $imageAlt }}">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="{{ $socialTitle }}">
  <meta name="twitter:description" content="{{ $description }} · Shared with RAVEN23">
  <meta name="twitter:image" content="{{ $imageUrl }}">
  <meta name="twitter:image:alt" content="{{ $imageAlt }}">
  <meta name="application-name" content="RAVEN23">
  <style>
    :root{color-scheme:dark;font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;background:#080808;color:#f7f7f7}
    *{box-sizing:border-box}
    body{margin:0;min-height:100vh;background:radial-gradient(ellipse at 85% 5%,rgba(255,0,0,.15),transparent 38%),#080808}
    a{color:inherit}
    .shell{width:min(100% - 36px,960px);margin:0 auto;padding:34px 0 28px}
    .brand{display:inline-flex;align-items:center;gap:11px;text-decoration:none;margin-bottom:28px}
    .brand-mark{width:38px;height:38px;border-radius:11px;display:grid;place-items:center;background:#f00;color:white;font-size:23px;font-weight:900}
    .brand-word{font-size:20px;font-weight:900;letter-spacing:-.8px}
    .brand-word span{color:#f00}
    .shared-label{margin-left:12px;padding:6px 9px;border:1px solid #353535;border-radius:999px;color:#aaa;font-size:10px;font-weight:800;letter-spacing:1.1px}
    .card{display:grid;grid-template-columns:minmax(210px,34%) minmax(0,1fr);gap:clamp(22px,4vw,46px);align-items:center;padding:clamp(18px,4vw,34px);border:1px solid #292929;border-radius:24px;background:linear-gradient(135deg,rgba(27,27,27,.98),rgba(12,12,12,.98));box-shadow:0 24px 80px rgba(0,0,0,.35)}
    .art{overflow:hidden;border-radius:15px;background:#191919;aspect-ratio:2/3;max-height:480px}
    .art img{display:block;width:100%;height:100%;object-fit:cover}
    .copy{min-width:0}
    .eyebrow{display:flex;flex-wrap:wrap;gap:10px;align-items:center;color:#f66;font-size:11px;font-weight:800;letter-spacing:1.35px}
    .eyebrow span{color:#858585}
    h1{margin:15px 0 12px;font-size:clamp(28px,4.5vw,48px);line-height:1.08;letter-spacing:-1.6px;overflow-wrap:anywhere}
    .detail{margin:0 0 18px;color:#aaa;font-size:14px}
    .description{margin:0;color:#c8c8c8;font-size:16px;line-height:1.75;overflow-wrap:anywhere}
    .actions{display:flex;flex-wrap:wrap;gap:12px;margin-top:28px}
    .button{display:inline-flex;align-items:center;justify-content:center;gap:10px;min-height:48px;padding:0 19px;border-radius:12px;text-decoration:none;font-size:14px;font-weight:800}
    .primary{background:#f00;color:#fff}
    .secondary{border:1px solid #414141;color:#ddd}
    .foot{margin:22px 2px 0;color:#777;font-size:12px;line-height:1.6}
    @media(max-width:650px){.shell{width:min(100% - 24px,480px);padding-top:22px}.brand{margin-bottom:18px}.card{grid-template-columns:minmax(0,1fr);gap:22px;padding:16px;border-radius:19px}.art{width:min(100%,250px);justify-self:center;max-height:360px}.copy{width:100%}h1{font-size:31px}.actions{display:grid;grid-template-columns:1fr}.button{width:100%}}
  </style>
</head>
<body>
  <main class="shell">
    <a class="brand" href="{{ $homeUrl }}" aria-label="RAVEN23 home">
      <span class="brand-mark" aria-hidden="true">R</span>
      <span class="brand-word">RAVEN<span>23</span></span>
      <span class="shared-label">SHARED WITH RAVEN23</span>
    </a>
    <article class="card">
      <div class="art">
        <img src="{{ $imageUrl }}" alt="{{ $imageAlt }}" fetchpriority="high">
      </div>
      <div class="copy">
        <p class="eyebrow">{{ $mediaLabel }} <span>· RAVEN23</span></p>
        <h1>{{ $title }}</h1>
        @if ($detailLabel)
          <p class="detail">{{ $detailLabel }}</p>
        @endif
        <p class="description">{{ $description }}</p>
        <div class="actions">
          <a class="button primary" href="{{ $canonicalUrl }}">Open in RAVEN23 <span aria-hidden="true">↗</span></a>
          <a class="button secondary" href="{{ $homeUrl }}">Visit the website</a>
        </div>
      </div>
    </article>
    <p class="foot">RAVEN23 is an independent Android entertainment app. Media artwork and metadata are provided by TMDB. RAVEN23 does not host video content.</p>
  </main>
</body>
</html>
