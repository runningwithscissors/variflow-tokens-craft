<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Motion;

/**
 * The motion script (1.5.0), written beside the motion stylesheet as tokens.<hash>.motion.js and
 * loaded with `defer` (or inline, where it waits for the DOM itself). Its source is part of the
 * build hash, so a changed script always gets new file names.
 *
 * - Until it runs, the stylesheet already holds entrances in their start state (browsers with
 *   scripting only, and for at most FAILSAFE: then they show without it), so the first screen
 *   never flashes in its end state first.
 * - It adds `vf-motion` to <html>, then next frame reveals (`vf-in`) the entrances on the first
 *   screen, so they play on load. Entrances already above the viewport are revealed at once.
 * - Run late (after LATE ms, near the failsafe, which may have shown them), the first screen is
 *   revealed before `vf-motion` goes on, so nothing that was seen hides again.
 * - One IntersectionObserver reveals each other entrance once, adding `vf-in`, and stops
 *   watching it. Its root reaches far above the viewport, so an entrance that is jumped past
 *   (End, an anchor link, a restored scroll position) still counts as seen and is revealed,
 *   rather than left hidden above the reader. Nothing runs on scroll events.
 * - Children of a `data-vf-stagger` container that are revealed together get `--vf-i`, their
 *   order in DOM order, capped at 7 (8 children), so long lists don't crawl.
 * - In the Builder's live canvas (the page carries its bridge script) and without
 *   IntersectionObserver it adds `vf-still` instead: everything shows, at rest.
 */
final class MotionScript
{
    /** How long the stylesheet holds entrances before showing them without the script. */
    public const FAILSAFE = '3s';
    /** From navigation start, past which the script treats itself as late (ms). */
    public const LATE = 2500;

    public static function source(): string
    {
        $cap = Motion::STAGGER_CAP - 1;
        $late = self::LATE;

        return '/* Variflow Tokens · motion */' . "\n" . <<<JS
(function () {
  var d = document, h = d.documentElement, c = h.classList;
  if (c.contains('vf-motion') || c.contains('vf-still')) return;
  if (!('IntersectionObserver' in window)) { c.add('vf-still'); return; }
  function reveal(els) {
    var seen = [];
    els.sort(function (a, b) { return a.compareDocumentPosition(b) & 4 ? -1 : 1; }).forEach(function (el) {
      var box = el.parentElement && el.parentElement.closest('[data-vf-stagger]');
      if (box) {
        var i = seen.indexOf(box), n = 0;
        if (i < 0) { seen.push(box, 0); } else { n = seen[i + 1] = seen[i + 1] + 1; }
        el.style.setProperty('--vf-i', Math.min(n, {$cap}));
      }
      el.classList.add('vf-in');
    });
  }
  function run() {
    if (d.querySelector('script[data-vfb-bridge]')) { c.add('vf-still'); return; }
    var first = [], later = [], vh = window.innerHeight || h.clientHeight;
    var late = window.performance && performance.now() > {$late};
    [].forEach.call(d.querySelectorAll('[data-vf-enter]'), function (el) {
      var r = el.getBoundingClientRect();
      if (r.bottom <= 0 || (late && r.top < vh)) el.classList.add('vf-in');
      else if (r.top < vh) first.push(el);
      else later.push(el);
    });
    c.add('vf-motion');
    void h.offsetWidth;
    if (first.length) requestAnimationFrame(function () { reveal(first); });
    var io = new IntersectionObserver(function (entries) {
      reveal(entries.filter(function (e) { return e.isIntersecting; }).map(function (e) { io.unobserve(e.target); return e.target; }));
    }, { rootMargin: '100000px 0px -10% 0px' });
    later.forEach(function (el) { io.observe(el); });
  }
  if (d.readyState === 'loading') d.addEventListener('DOMContentLoaded', run); else run();
})();

JS;
    }
}
