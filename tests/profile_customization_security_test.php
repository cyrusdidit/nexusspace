<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/profile_customization.php';

$failures = [];
$assertionCount = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$assertionCount): void {
    $assertionCount++;
    if (!$condition) $failures[] = $message;
};

$unsafeTemplate = <<<'HTML'
<div id="collision" data-post-delete data-profile-style="post.card" onclick="alert(1)" style="position:fixed">
    <script>alert(1)</script>
    <a href="javascript:alert(1)" data-profile-appearance-toggle>Bad link</a>
    {{profile_header}}{{profile_header}}{{bio}}{{top_eight}}{{posts}}
</div>
HTML;
$safeTemplate = sanitizeProfileTemplate($unsafeTemplate);
$assert(!str_contains(strtolower($safeTemplate), '<script'), 'Script elements must be removed.');
$forgedRootTemplate = sanitizeProfileTemplate('<script id="profile-template-root">alert(1)</script>{{bio}}');
$assert(!str_contains(strtolower($forgedRootTemplate), '<script'), 'User markup cannot reuse the sanitizer root ID to preserve blocked elements.');
$assert(!str_contains(sanitizeProfileTemplate('<img src="//tracker.example/image.png">'), 'tracker.example'), 'Protocol-relative external resource URLs must be removed.');
$assert(!str_contains(sanitizeProfileTemplate('<img src="\\\\tracker.example\\image.png">'), 'tracker.example'), 'Backslash-based external resource URLs must be removed.');
$assert(!str_contains(strtolower(sanitizeProfileTemplate('<a href="java&#x09;script:alert(1)">bad</a>')), 'javascript:'), 'Entity-decoded control characters cannot hide unsafe URL schemes.');
$assert(!str_contains(sanitizeProfileTemplate('<img src="data:image/svg+xml,%3Csvg%3E">'), 'data:image'), 'Data URLs cannot be used for profile images.');
$foreignMarkup = sanitizeProfileTemplate('<svg><script>alert(1)</script></svg><math><mi>x</mi></math><iframe src="https://attacker.example"></iframe>');
$assert(!preg_match('/<(?:svg|math|iframe|script)\b/i', $foreignMarkup), 'SVG, MathML, and embedded foreign markup must be removed.');
$assert(!str_contains(sanitizeProfileTemplate('</div><img src="https://attacker.example/x" onerror="alert(1)"><div>{{bio}}'), 'attacker.example'), 'Markup closed outside the sanitizer wrapper must not be returned.');
$assert(!preg_match('/\s(?:id|data-[a-z0-9_-]+|onclick|style)\s*=/i', $safeTemplate), 'IDs, data hooks, event handlers, and inline styles must be removed.');
$assert(!str_contains(strtolower($safeTemplate), 'javascript:'), 'JavaScript links must be removed.');
$assert(substr_count($safeTemplate, '{{profile_header}}') === 1, 'Functional placeholders must not be duplicated.');
$safeDefaultTemplate = sanitizeProfileTemplate(DEFAULT_PROFILE_TEMPLATE);
$assert(str_contains($safeDefaultTemplate, '<aside class="profile-sidebar">'), 'The default profile sidebar must survive HTML sanitization.');
$assert(strpos($safeDefaultTemplate, '{{posts}}') > strpos($safeDefaultTemplate, '</aside>'), 'The default posts module must remain outside the profile sidebar.');
$allowlistedMarkup = sanitizeProfileTemplate('<section class="custom"><p aria-label="safe">Hello <strong>there</strong></p><x-profile-hook onclick="alert(1)">bad</x-profile-hook><img src="https://images.example.test/a.png" alt="A photo"></section>');
$assert(!str_contains(strtolower($allowlistedMarkup), '<x-profile-hook'), 'Unapproved/custom elements must be removed.');
$assert(str_contains($allowlistedMarkup, '<p aria-label="safe">Hello <strong>there</strong></p>'), 'Safe presentational elements and accessibility attributes must remain.');
$assert(str_contains($allowlistedMarkup, 'alt="A photo"'), 'Safe image text alternatives must remain.');
$dangerousAttributes = sanitizeProfileTemplate('<a href="https://example.test" name="anchor" is="x-link" formaction="/delete" target="_self" rel="opener">link</a><img src="https://images.example.test/a.png" onerror="alert(1)" fetchpriority="high">');
$assert(!preg_match('/\s(?:name|is|formaction|onerror|fetchpriority)\s*=/i', $dangerousAttributes), 'Attributes outside the explicit HTML allowlist must be removed.');
$assert(!str_contains($dangerousAttributes, 'target="_self"') && !str_contains($dangerousAttributes, 'rel="opener"'), 'User-provided link navigation attributes must be discarded.');
$assert(str_contains($dangerousAttributes, 'target="_blank"') && str_contains($dangerousAttributes, 'rel="noopener noreferrer"'), 'Links must receive application-owned safe navigation attributes.');
$assert(str_contains(decorateProfileTemplate('<div class="profile-layout"><aside class="profile-sidebar"></aside></div>'), 'data-profile-style="layout.root"'), 'Approved layout targets must be restored by the application.');

$validAnimation = <<<'CSS'
@keyframes sparkle {
    from { opacity: 0; transform: scale(.95); }
    50% { opacity: 1; }
    to { opacity: .5; }
}
.profile-identity h1 { animation: sparkle 2s infinite; color: #123456; }
CSS;
$safeCss = sanitizeAndScopeProfileCss($validAnimation);
$assert(str_contains($safeCss, '@keyframes nexus-custom-'), 'Custom keyframes must receive an isolated name.');
$assert((bool) preg_match('/animation:\s*nexus-custom-[a-f0-9]{10}-sparkle/', $safeCss), 'Animation references must use the isolated keyframe name.');
$assert(str_contains($safeCss, '.profile-custom-content .profile-identity h1'), 'Selectors must be scoped to profile content.');
$assert(sanitizeAndScopeProfileCss('@import "https://example.com/x.css"; .x { color: red; }') === '', '@import must be blocked.');
$assert(sanitizeAndScopeProfileCss('.x { position: fixed; inset: 0; }') === '', 'Fixed positioning must be blocked.');
$assert(sanitizeAndScopeProfileCss('@keyframes bad { sideways { opacity: 0; } } .x { animation: bad 1s; }') === '', 'Invalid keyframe selectors must be blocked.');
$assert(!str_contains(sanitizeAndScopeProfileCss('body { color: red; } .safe { color: blue; }'), '.profile-custom-content body'), 'Global body selectors must be ignored.');
$mixedSelectors = sanitizeAndScopeProfileCss('html, :root, .safe { color: blue; }');
$assert(!preg_match('/(?:^|[,\s])(?:html|:root)(?:$|[\s,{])/', $mixedSelectors), 'Global selectors must be discarded even when grouped with safe selectors.');
$assert(str_contains($mixedSelectors, '.profile-custom-content .safe'), 'Safe selectors in mixed selector groups should remain scoped.');
$assert(sanitizeAndScopeProfileCss('[class~="profile-icon-button"] { display: none; }') === '', 'Protected controls cannot be selected through class attribute selectors.');
$mixedProtectedSelectors = sanitizeAndScopeProfileCss('.safe, [class*="profile-sidebar-actions"] { color: red; }');
$assert(str_contains($mixedProtectedSelectors, '.profile-custom-content .safe') && !str_contains($mixedProtectedSelectors, 'profile-sidebar-actions'), 'Protected control selectors must be removed from mixed groups.');
$assert(sanitizeAndScopeProfileCss('.x { background/**/-image: u/**/rl(https://attacker.example/a); }') === '', 'Comments cannot obfuscate blocked CSS URL syntax.');
$assert(sanitizeAndScopeProfileCss('.x { background-image: image-set("https://attacker.example/a.png" 1x); }') === '', 'image-set string URLs must be blocked as external CSS resources.');
$assert(sanitizeAndScopeProfileCss('.x { background-image: -webkit-image-set("https://attacker.example/a.png" 1x); }') === '', 'WebKit image-set string URLs must be blocked as external CSS resources.');
$assert(sanitizeAndScopeProfileCss('@keyframes track { to { background-image: image-set("https://attacker.example/a.png" 1x); } }') === '', 'Keyframes must not load external image-set resources.');
$assert(sanitizeAndScopeProfileCss('.x { color: red; } </style><script>alert(1)</script>') === '', 'Style-element termination markup must fail closed.');
$assert(sanitizeAndScopeProfileCss('.x { color: r\\65 d; }') === '', 'CSS escapes must be rejected before browser parsing.');
$assert(sanitizeAndScopeProfileCss('@supports (display: grid) { .x { display: grid; } }') === '', 'Unsupported nested at-rules must fail closed.');

$settings = normalizeProfileSimpleSettings([
    'post.title' => ['font_size' => 999, 'text_color' => '#ABCDEF', 'animation' => 'wiggle'],
    'post.composer-body' => ['font_size' => 14],
    'unknown.target' => ['font_size' => 20],
]);
$assert(($settings['post.title']['font_size'] ?? null) === 72, 'Simple numeric settings must be clamped.');
$assert(($settings['post.composer-body']['font_size'] ?? null) === 14, 'The profile post composer body must be an editable simple-style target.');
$assert(($settings['post.title']['text_color'] ?? null) === '#abcdef', 'Simple colors must be normalized.');
$assert(!isset($settings['unknown.target']), 'Unknown style targets must be discarded.');
$assert(str_contains(renderProfileSimpleCss($settings, 999), '--profile-sidebar-width: 640px'), 'Sidebar width must be clamped in rendered CSS.');
$unsafeColors = normalizeProfileSimpleSettings(['post.title' => [
    'text_color' => 'red; background-image: url(https://attacker.example/x)',
    'background_color' => '#12345678',
    'border_color' => '#12zz56',
]]);
$assert(!isset($unsafeColors['post.title']), 'Non-hex color values must not enter generated profile CSS.');

if ($failures) {
    fwrite(STDERR, "Profile customization security tests failed:\n- " . implode("\n- ", $failures) . "\n");
    exit(1);
}

echo "Profile customization security tests passed ({$assertionCount} assertions).\n";
