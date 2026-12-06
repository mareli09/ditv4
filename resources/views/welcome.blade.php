@php
    $s = $publicStats ?? null;
    $slides = json_decode($contents['carousel_images'] ?? '[]', true) ?: [];
    $imageUrl = fn ($img) => \App\Models\WebsiteContent::mediaUrl($img);
    // CMS caption: [words] in square brackets are highlighted in the accent color
    $headline = fn (?string $text) => filled($text) ? preg_replace('/\[(.+?)\]/', '<strong>$1</strong>', e($text)) : null;
    $aboutImage = \App\Models\WebsiteContent::mediaUrl($contents['about_image'] ?? null);
    $programInfo = [
        'Literacy' => ['fa-book-open', 'Reading, writing and numeracy sessions for children and adults.'],
        'Health' => ['fa-heart-pulse', 'Health awareness, screening and wellness activities with partners.'],
        'Livelihood' => ['fa-hand-holding-dollar', 'Skills training that helps families earn and manage income.'],
        'Environment' => ['fa-leaf', 'Clean-ups, tree planting and sustainability education.'],
        'Digital Literacy' => ['fa-laptop', 'Computer, internet and online-safety skills for the community.'],
        'Disaster Preparedness' => ['fa-house-flood-water', 'Readiness drills and risk-reduction planning with barangays.'],
    ];
    $rings = [
        ['value' => $s['rates']['attendance'] ?? null, 'label' => 'Attendance', 'note' => 'of target participants attended'],
        ['value' => $s['rates']['response'] ?? null, 'label' => 'Feedback', 'note' => 'of participants answered the evaluation'],
        ['value' => $s['rates']['satisfaction'] ?? null, 'label' => 'Satisfaction', 'note' => 'average rating (all scales harmonized)'],
    ];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>4CESO | Community Extension Services Office</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --ink: var(--t-dark, #111214);
            --ink-2: var(--t-dark-2, #2b2d31);
            --yellow: var(--t-accent, #ffcc00);
            --yellow-dark: var(--t-accent-strong, #e6b800);
            --on-accent: var(--t-on-accent, #111214);
            --paper: #ffffff;
            --mist: #f1f2f4;
            --muted: #6b7078;
        }
        body { font-family: 'Montserrat', 'Segoe UI', sans-serif; color: var(--ink); background: var(--paper); }
        h1, h2, h3, h4, .section-title { font-weight: 800; letter-spacing: .02em; }
        .section-title { text-transform: uppercase; font-size: 1.6rem; margin-bottom: .6rem; }
        .title-rule { width: 46px; height: 3px; background: var(--yellow); margin: 0 auto 1.6rem; border: 0; opacity: 1; }
        .on-yellow .title-rule { background: var(--on-accent); }
        .lead-muted { color: var(--muted); max-width: 760px; margin: 0 auto; font-size: .98rem; line-height: 1.75; }
        .scroll-cue { display: block; text-align: center; color: inherit; opacity: .6; margin-top: 1.8rem; font-size: 1.3rem; }
        .scroll-cue:hover { opacity: 1; color: inherit; }

        /* ---------- navigation + hero ---------- */
        .site-nav { position: absolute; top: 0; left: 0; right: 0; z-index: 20; padding: 22px 0; }
        .brand { color: #fff; font-weight: 800; font-size: 1.45rem; text-decoration: none; letter-spacing: .04em; }
        .brand .brand-text { color: #fff; }
        .brand .brand-text span { color: var(--yellow); }
        .brand:hover { color: #fff; }
        .site-nav .nav-link { color: rgba(255,255,255,.82); font-size: .74rem; font-weight: 600; letter-spacing: .14em; text-transform: uppercase; padding: 8px 14px !important; }
        .site-nav .nav-link:hover, .site-nav .nav-link.active { color: var(--yellow); }
        .btn-yellow { background: var(--yellow); color: var(--on-accent); border: 0; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; border-radius: 999px; padding: 10px 28px; font-size: .8rem; }
        .btn-yellow:hover { background: var(--yellow-dark); color: var(--on-accent); }
        .btn-ghost { border: 1px solid rgba(255,255,255,.6); color: #fff; border-radius: 999px; padding: 8px 22px; font-size: .75rem; font-weight: 600; letter-spacing: .1em; text-transform: uppercase; }
        .btn-ghost:hover { background: #fff; color: var(--ink); }
        .navbar-toggler { border-color: rgba(255,255,255,.5); }

        .hero { position: relative; background: var(--ink); color: #fff; min-height: 600px; overflow: hidden; }
        .hero .carousel-item { min-height: 600px; background-size: cover; background-position: center; }
        .hero .carousel-item::before { content: ''; position: absolute; inset: 0;
            background: radial-gradient(ellipse at 30% 25%, color-mix(in srgb, var(--ink) 55%, rgba(120,124,132,.6)) 0%, color-mix(in srgb, var(--ink) 88%, transparent) 55%, color-mix(in srgb, var(--ink) 70%, #000) 100%); }
        .hero-caption { position: relative; z-index: 2; min-height: 600px; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 120px 15% 90px; }
        .hero-caption .eyebrow { color: var(--yellow); font-size: .75rem; font-weight: 700; letter-spacing: .3em; text-transform: uppercase; margin-bottom: 1rem; }
        .hero-caption h1 { font-size: clamp(1.6rem, 3.6vw, 2.7rem); font-weight: 500; text-transform: uppercase; line-height: 1.35; margin-bottom: 1.6rem; }
        .hero-caption h1 strong { color: var(--yellow); font-weight: 800; }
        .hero .carousel-control-prev, .hero .carousel-control-next { width: 8%; z-index: 3; }
        .hero .carousel-control-prev i, .hero .carousel-control-next i { font-size: 2rem; color: #fff; opacity: .8; }
        .hero .carousel-indicators { z-index: 3; margin-bottom: 1.8rem; }
        .hero .carousel-indicators [data-bs-target] { width: 9px; height: 9px; border-radius: 50%; border: 1px solid #fff; background: transparent; opacity: 1; margin: 0 6px; }
        .hero .carousel-indicators .active { background: var(--yellow); border-color: var(--yellow); }
        .hero-call { position: absolute; left: 5%; bottom: 34px; z-index: 4; width: 54px; height: 54px; border-radius: 50%;
            background: var(--yellow); color: var(--on-accent); display: flex; align-items: center; justify-content: center; font-size: 1.25rem; text-decoration: none; box-shadow: 0 6px 18px rgba(0,0,0,.35); }
        .hero-call:hover { color: var(--on-accent); transform: scale(1.06); }

        /* ---------- sections ---------- */
        .band-yellow { background: var(--yellow); padding: 70px 0 40px; }
        .band-white { background: var(--paper); padding: 70px 0 40px; }
        .band-mist { background: var(--mist); padding: 70px 0 40px; }
        .band-yellow { color: var(--on-accent); }
        .band-yellow .lead-muted { color: var(--on-accent); opacity: .85; }

        .program { text-align: center; padding: 10px 18px 26px; }
        .program .icon { width: 104px; height: 104px; border-radius: 50%; background: var(--yellow); display: inline-flex; align-items: center; justify-content: center;
            font-size: 2.3rem; color: var(--on-accent); margin-bottom: 1.1rem; transition: transform .2s ease, box-shadow .2s ease; }
        .program:hover .icon { transform: translateY(-4px); box-shadow: 0 12px 24px rgba(255,204,0,.35); }
        .program h3 { font-size: .95rem; text-transform: uppercase; letter-spacing: .06em; margin-bottom: .45rem; }
        .program p { color: var(--muted); font-size: .82rem; line-height: 1.6; margin-bottom: .55rem; }
        .program .count { display: inline-block; font-size: .72rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; border-bottom: 2px solid var(--yellow); padding-bottom: 2px; }

        .numbers { background: var(--ink); color: #fff; padding: 46px 0; }
        .numbers .num { font-size: clamp(2rem, 4vw, 2.8rem); font-weight: 800; color: var(--yellow); line-height: 1; }
        .numbers .lbl { font-size: .72rem; letter-spacing: .16em; text-transform: uppercase; color: rgba(255,255,255,.75); margin-top: .5rem; }

        .mv { color: var(--muted); font-size: .9rem; line-height: 1.8; }
        .mv h4 { color: var(--ink); font-size: .85rem; letter-spacing: .14em; text-transform: uppercase; margin-bottom: .6rem; }
        .about-photo { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 4px; box-shadow: 14px 14px 0 var(--yellow); }
        .ring-wrap { text-align: center; }
        .ring { --p: 0; width: 118px; height: 118px; border-radius: 50%; margin: 0 auto .7rem; display: grid; place-items: center;
            background: conic-gradient(var(--yellow) calc(var(--p) * 1%), var(--ink) 0); }
        .ring::before { content: attr(data-value); width: 98px; height: 98px; border-radius: 50%; background: var(--mist);
            display: grid; place-items: center; font-weight: 800; font-size: 1.35rem; grid-area: 1 / 1; }
        .ring-wrap h5 { font-size: .74rem; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; margin-bottom: .2rem; }
        .ring-wrap small { color: var(--muted); font-size: .74rem; display: block; max-width: 170px; margin: 0 auto; }

        .chart-card { background: #fff; border-radius: 4px; padding: 22px; height: 100%; box-shadow: 0 1px 0 rgba(0,0,0,.04); border-top: 3px solid var(--yellow); }
        .chart-card h5 { font-size: .8rem; letter-spacing: .12em; text-transform: uppercase; font-weight: 700; margin-bottom: 1rem; }
        .chart-box { position: relative; height: 280px; }
        .note { font-size: .78rem; color: var(--muted); }

        .news-item { border-left: 3px solid var(--yellow); padding: 6px 0 6px 16px; margin-bottom: 18px; }
        .news-item p { margin: 0; font-weight: 600; font-size: .95rem; }
        .cta-card { background: var(--ink); color: #fff; border-radius: 4px; padding: 40px 32px; height: 100%; display: flex; flex-direction: column; justify-content: center; }
        .cta-card h3 { text-transform: uppercase; font-size: 1.35rem; }
        .cta-card p { color: rgba(255,255,255,.75); }

        .contact-form .form-control { background: #fff; border: 1px solid #e2e4e8; border-radius: 2px; font-size: .88rem; padding: 12px 14px; }
        .contact-form .form-control:focus { box-shadow: 0 0 0 2px var(--yellow); border-color: var(--yellow); }
        .contact-info li { margin-bottom: 14px; font-size: .9rem; color: var(--muted); }
        .contact-info i { width: 34px; height: 34px; border-radius: 50%; background: var(--yellow); color: var(--on-accent); display: inline-flex; align-items: center; justify-content: center; margin-right: 10px; font-size: .85rem; }

        .site-footer { background: var(--ink-2); color: rgba(255,255,255,.72); padding: 50px 0 26px; font-size: .82rem; }
        .site-footer h6 { color: #fff; font-size: .72rem; letter-spacing: .18em; text-transform: uppercase; margin-bottom: 1rem; }
        .site-footer a { color: rgba(255,255,255,.72); text-decoration: none; }
        .site-footer a:hover { color: var(--yellow); }
        .social a { width: 34px; height: 34px; border-radius: 50%; border: 1px solid rgba(255,255,255,.5); display: inline-flex; align-items: center; justify-content: center; margin-right: 8px; }
        .social a:hover { background: var(--yellow); border-color: var(--yellow); color: var(--on-accent); }
        .footer-bottom { border-top: 1px solid rgba(255,255,255,.12); margin-top: 32px; padding-top: 20px; font-size: .75rem; }

        @media (max-width: 991px) {
            .site-nav .navbar-collapse { background: rgba(17,18,20,.96); padding: 12px; margin-top: 10px; }
        }
        @media (max-width: 576px) {
            .hero, .hero .carousel-item, .hero-caption { min-height: 520px; }
            .hero-caption { padding: 110px 10% 80px; }
            .hero-call { width: 46px; height: 46px; }
        }
    </style>
    @include('partials.brand-head', ['portal' => false])
</head>
<body>

{{-- ======================= NAV + HERO ======================= --}}
<header class="hero" id="home">
    <nav class="site-nav navbar navbar-expand-lg">
        <div class="container">
            <a class="brand d-flex align-items-center gap-2" href="{{ route('home') }}"><img src="{{ asset('images/4ceso-icon-192.png') }}" alt="4CESO emblem" class="brand-logo" style="width:42px;height:42px;"><span class="brand-text"><span>4</span>CESO</span></a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#siteMenu" aria-label="Menu">
                <i class="fas fa-bars text-white"></i>
            </button>
            <div class="collapse navbar-collapse justify-content-end" id="siteMenu">
                <ul class="navbar-nav align-items-lg-center">
                    <li class="nav-item"><a class="nav-link active" href="#home">Home</a></li>
                    <li class="nav-item"><a class="nav-link" href="#programs">Programs</a></li>
                    <li class="nav-item"><a class="nav-link" href="#impact">Impact</a></li>
                    <li class="nav-item"><a class="nav-link" href="#about">About</a></li>
                    <li class="nav-item"><a class="nav-link" href="{{ route('announcements.index') }}">News</a></li>
                    <li class="nav-item"><a class="nav-link" href="#contact">Contact</a></li>
                    <li class="nav-item ms-lg-3 mt-2 mt-lg-0">
                        @guest
                            <a class="btn btn-ghost" href="{{ route('login') }}">Login</a>
                        @else
                            <form method="POST" action="{{ route('logout') }}" class="d-inline">@csrf<button class="btn btn-ghost">Logout</button></form>
                        @endguest
                    </li>
                </ul>
            </div>
        </div>
    </nav>

    <div id="heroCarousel" class="carousel slide carousel-fade" data-bs-ride="carousel" data-bs-interval="6500">
        @if(count($slides) > 1)
        <div class="carousel-indicators">
            @foreach($slides as $i => $img)
                <button type="button" data-bs-target="#heroCarousel" data-bs-slide-to="{{ $i }}" class="{{ $i === 0 ? 'active' : '' }}" aria-label="Slide {{ $i + 1 }}"></button>
            @endforeach
        </div>
        @endif
        <div class="carousel-inner">
            @forelse($slides as $i => $img)
                <div class="carousel-item {{ $i === 0 ? 'active' : '' }}" style="background-image: url('{{ $imageUrl($img) }}');">
                    <div class="hero-caption">
                        <div class="eyebrow">Community Extension Services Office</div>
                        <h1>{!! $headline($contents['hero_caption_' . ($i + 1)] ?? null) ?? 'Outreach programs that<br><strong>change communities</strong><br>one activity at a time' !!}</h1>
                        <div class="d-flex gap-2 flex-wrap justify-content-center">
                            <a href="{{ route('community.register') }}" class="btn btn-yellow">{{ $contents['cta_button_text'] ?? 'Join us' }}</a>
                            <a href="#programs" class="btn btn-ghost">Our programs</a>
                        </div>
                    </div>
                </div>
            @empty
                <div class="carousel-item active">
                    <div class="hero-caption">
                        <div class="eyebrow">Community Extension Services Office</div>
                        <h1>Outreach programs that<br><strong>change communities</strong><br>one activity at a time</h1>
                        <a href="{{ route('community.register') }}" class="btn btn-yellow">{{ $contents['cta_button_text'] ?? 'Join us' }}</a>
                    </div>
                </div>
            @endforelse
        </div>
        @if(count($slides) > 1)
        <button class="carousel-control-prev" type="button" data-bs-target="#heroCarousel" data-bs-slide="prev" aria-label="Previous"><i class="fas fa-chevron-left"></i></button>
        <button class="carousel-control-next" type="button" data-bs-target="#heroCarousel" data-bs-slide="next" aria-label="Next"><i class="fas fa-chevron-right"></i></button>
        @endif
    </div>

    @if(!empty($contents['contact_number']))
        <a class="hero-call" href="tel:{{ preg_replace('/[^0-9+]/', '', $contents['contact_number']) }}" title="Call {{ $contents['contact_number'] }}"><i class="fas fa-phone"></i></a>
    @endif
</header>

{{-- ======================= SERVICES INTRO (yellow) ======================= --}}
<section class="band-yellow on-yellow text-center" id="services">
    <div class="container">
        <h2 class="section-title">Our Services</h2>
        <hr class="title-rule">
        <p class="lead-muted">{{ $contents['about_description'] ?? 'We provide quality extension programs and services to our partner communities.' }}</p>
        <a href="#programs" class="scroll-cue" aria-label="Scroll to programs"><i class="fas fa-chevron-down"></i></a>
    </div>
</section>

{{-- ======================= PROGRAMS (white) ======================= --}}
<section class="band-white" id="programs">
    <div class="container">
        <div class="text-center">
            <h2 class="section-title">Our Programs</h2>
            <hr class="title-rule">
        </div>
        <div class="row justify-content-center">
            @foreach($programInfo as $type => [$icon, $text])
                <div class="col-sm-6 col-lg-4 program">
                    <div class="icon"><i class="fas {{ $icon }}"></i></div>
                    <h3>{{ $type }}</h3>
                    <p>{{ $text }}</p>
                    @if($s)
                        <span class="count">{{ number_format($s['byProgramType'][$type] ?? 0) }} {{ ($s['byProgramType'][$type] ?? 0) === 1 ? 'activity' : 'activities' }}</span>
                    @endif
                </div>
            @endforeach
        </div>
        <a href="#impact" class="scroll-cue" aria-label="Scroll to impact"><i class="fas fa-chevron-down" style="color: var(--yellow-dark);"></i></a>
    </div>
</section>

{{-- ======================= NUMBERS (dark strip) ======================= --}}
@if($s)
<section class="numbers" id="impact">
    <div class="container">
        <div class="row text-center g-4">
            <div class="col-6 col-lg-3"><div class="num">{{ number_format($s['activities']) }}</div><div class="lbl">Outreach activities held</div></div>
            <div class="col-6 col-lg-3"><div class="num">{{ number_format($s['participants']) }}</div><div class="lbl">Participants served</div></div>
            <div class="col-6 col-lg-3"><div class="num">{{ number_format($s['communities']) }}</div><div class="lbl">Communities reached</div></div>
            <div class="col-6 col-lg-3"><div class="num">{{ number_format($s['programs']) }}</div><div class="lbl">Programs</div></div>
        </div>
    </div>
</section>
@endif

{{-- ======================= ABOUT + IMPACT RINGS (mist) ======================= --}}
<section class="band-mist" id="about">
    <div class="container">
        <div class="text-center">
            <h2 class="section-title">About Us</h2>
            <hr class="title-rule">
        </div>
        <div class="row g-4 mv mb-5 align-items-center justify-content-center">
            @if($aboutImage)
                <div class="col-lg-5">
                    <img src="{{ $aboutImage }}" alt="CESO outreach" class="about-photo">
                </div>
            @endif
            <div class="{{ $aboutImage ? 'col-lg-6' : 'col-lg-10' }}">
                <div class="row g-4">
                    <div class="{{ $aboutImage ? 'col-12' : 'col-md-6' }}"><h4>Mission</h4><p class="mb-0">{{ $contents['mission'] ?? '' }}</p></div>
                    <div class="{{ $aboutImage ? 'col-12' : 'col-md-6' }}"><h4>Vision</h4><p class="mb-0">{{ $contents['vision'] ?? '' }}</p></div>
                </div>
            </div>
        </div>

        @if($s)
        <div class="row g-4 justify-content-center">
            @foreach($rings as $ring)
                <div class="col-6 col-md-4 col-lg-2 ring-wrap">
                    <div class="ring" style="--p: {{ $ring['value'] ?? 0 }};" data-value="{{ $ring['value'] !== null ? $ring['value'] . '%' : '—' }}"></div>
                    <h5>{{ $ring['label'] }}</h5>
                    <small>{{ $ring['note'] }}</small>
                </div>
            @endforeach
            <div class="col-6 col-md-4 col-lg-2 ring-wrap">
                <div class="ring" style="--p: 100;" data-value="{{ $s['beneficiaryGroups'] }}"></div>
                <h5>Sectors</h5><small>beneficiary groups served</small>
            </div>
            <div class="col-6 col-md-4 col-lg-2 ring-wrap">
                <div class="ring" style="--p: 100;" data-value="{{ count($s['byProgramType']) }}"></div>
                <h5>Program areas</h5><small>types of outreach delivered</small>
            </div>
        </div>
        @endif

        {{-- Outreach at a glance: aggregate charts only (no classifications, no individual comments) --}}
        @if($s && $s['activities'] > 0)
        <div class="row g-4 mt-4">
            <div class="col-lg-7">
                <div class="chart-card">
                    <h5>Participants served per academic year</h5>
                    <div class="chart-box"><canvas id="yearChart" aria-label="Participants per academic year"></canvas></div>
                </div>
            </div>
            <div class="col-lg-5">
                <div class="chart-card">
                    <h5>Activities by program area</h5>
                    <div class="chart-box"><canvas id="typeChart" aria-label="Activities by program area"></canvas></div>
                </div>
            </div>
        </div>
        <p class="note text-center mt-3 mb-0">{{ $s['demo'] ? 'Sample figures for demonstration.' : 'Figures are totals over completed outreach activities.' }} Individual feedback and evaluation results are not published.</p>
        @endif
        <a href="#contact" class="scroll-cue" aria-label="Scroll to contact"><i class="fas fa-chevron-down"></i></a>
    </div>
</section>

{{-- ======================= NEWS + CTA ======================= --}}
@php($news = array_filter([$contents['news_1'] ?? null, $contents['news_2'] ?? null, $contents['news_3'] ?? null]))
<section class="band-white">
    <div class="container">
        <div class="row g-4">
            <div class="col-lg-6">
                <h2 class="section-title" style="font-size: 1.3rem;">Latest News</h2>
                <hr class="title-rule ms-0">
                @forelse($news as $item)
                    <div class="news-item"><p>{{ $item }}</p></div>
                @empty
                    <p class="text-muted">No news at the moment.</p>
                @endforelse
                <a href="{{ route('announcements.index') }}" class="small fw-bold text-dark text-decoration-none">All announcements <i class="fas fa-arrow-right ms-1"></i></a>
            </div>
            <div class="col-lg-6">
                <div class="cta-card">
                    <h3>{{ $contents['cta_heading'] ?? 'Want to be part of the community?' }}</h3>
                    <p>{{ $contents['cta_description'] ?? 'Join our extension programs and make a difference.' }}</p>
                    <div><a href="{{ route('community.register') }}" class="btn btn-yellow mt-2">{{ $contents['cta_button_text'] ?? 'Join us' }}</a></div>
                </div>
            </div>
        </div>
    </div>
</section>

{{-- ======================= CONTACT ======================= --}}
<section class="band-mist pb-5" id="contact">
    <div class="container">
        <div class="text-center">
            <h2 class="section-title">Contact Us</h2>
            <hr class="title-rule">
        </div>
        @if(session('success'))
            <div class="alert alert-success text-center mx-auto" style="max-width: 720px;">{{ session('success') }}</div>
        @endif
        <div class="row g-4 justify-content-center">
            <div class="col-lg-6">
                <form method="POST" action="{{ route('contact.send') }}" class="contact-form">
                    @csrf
                    <div class="row g-3">
                        <div class="col-sm-6"><input name="name" class="form-control" placeholder="Your Name" aria-label="Your name"></div>
                        <div class="col-sm-6"><input name="email" type="email" class="form-control" placeholder="Your Email" aria-label="Your email"></div>
                        <div class="col-12"><textarea name="message" class="form-control" rows="5" placeholder="Your Message" aria-label="Your message"></textarea></div>
                        <div class="col-12 text-center"><button class="btn btn-yellow px-5">Send</button></div>
                    </div>
                </form>
            </div>
            <div class="col-lg-4">
                <ul class="list-unstyled contact-info mt-2">
                    <li><i class="fas fa-envelope"></i>{{ $contents['contact_email'] ?? 'ceso@example.edu.ph' }}</li>
                    <li><i class="fas fa-phone"></i>{{ $contents['contact_number'] ?? '+63 900 000 0000' }}</li>
                    <li><i class="fas fa-location-dot"></i>{{ $contents['contact_address'] ?? 'Sample City, Philippines' }}</li>
                </ul>
            </div>
        </div>
    </div>
</section>

{{-- ======================= FOOTER ======================= --}}
<footer class="site-footer">
    <div class="container">
        <div class="row g-4">
            <div class="col-md-4">
                <h6>Contact</h6>
                <div>{{ $contents['contact_address'] ?? '' }}</div>
                <div>{{ $contents['contact_email'] ?? '' }}</div>
                <div>{{ $contents['contact_number'] ?? '' }}</div>
            </div>
            <div class="col-md-5">
                <h6>Privacy</h6>
                <p class="mb-2">{{ $contents['privacy_notice'] ?? 'Privacy notice (RA 10173): personal data is processed only for outreach services. Feedback comments are analysed anonymously for program improvement only when you give research consent.' }}</p>
                <a href="#" title="{{ $contents['privacy_policy'] ?? '' }}">Privacy Policy</a> ·
                <a href="#" title="{{ $contents['terms_of_service'] ?? '' }}">Terms of Service</a> ·
                <a href="#" title="{{ $contents['accessibility'] ?? '' }}">Accessibility</a>
            </div>
            <div class="col-md-3 text-md-end">
                <h6>Follow Us</h6>
                <div class="social">
                    @if(!empty($contents['facebook_url']))<a href="{{ $contents['facebook_url'] }}" aria-label="Facebook"><i class="fab fa-facebook-f"></i></a>@endif
                    @if(!empty($contents['instagram_url']))<a href="{{ $contents['instagram_url'] }}" aria-label="Instagram"><i class="fab fa-instagram"></i></a>@endif
                    @if(!empty($contents['youtube_url']))<a href="{{ $contents['youtube_url'] }}" aria-label="YouTube"><i class="fab fa-youtube"></i></a>@endif
                    @if(!empty($contents['contact_email']))<a href="mailto:{{ $contents['contact_email'] }}" aria-label="E-mail"><i class="fas fa-envelope"></i></a>@endif
                </div>
            </div>
        </div>
        <div class="footer-bottom d-flex justify-content-between flex-wrap gap-2">
            <span>{{ $contents['footer_copyright'] ?? '© ' . date('Y') . ' 4CESO · Community Extension Services Office' }}</span>
            <a href="{{ route('login') }}">Staff login</a>
        </div>
    </div>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
@if($s && $s['activities'] > 0)
    @vite('resources/js/ml-charts.js')
    @php($years = $s['participantsByYear'])
    @php($types = $s['byProgramType'])
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        if (!window.MlCharts) return;
        const { makeChart } = window.MlCharts;
        const years = @json(array_keys($years));
        const people = @json(array_values($years));
        const types = @json(array_keys($types));
        const counts = @json(array_values($types));
        makeChart('yearChart', {
            type: 'bar',
            data: { labels: years, datasets: [{ label: 'Participants', data: people, backgroundColor: @json($theme['accent'] ?? '#ffcc00'), borderColor: @json($theme['dark'] ?? '#111214'), borderWidth: 0, borderRadius: 3 }] },
            options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, grid: { color: '#eceef1' } }, x: { grid: { display: false } } } },
        });
        makeChart('typeChart', {
            type: 'doughnut',
            data: { labels: types, datasets: [{ data: counts, borderColor: '#fff', borderWidth: 2,
                backgroundColor: [@json($theme['accent'] ?? '#ffcc00'), @json($theme['dark'] ?? '#111214'), @json($theme['dark_2'] ?? '#2b2d31'), '#8a8f98', '#c9cdd3', '#4b4f56', '#e5e7eb'] }] },
            options: { cutout: '62%', plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 11 } } } } },
        });
    });
    </script>
@endif
</body>
</html>
