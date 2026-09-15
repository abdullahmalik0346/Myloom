/* ==========================================================================
   MyLoom — the camera bubble, on the page, while recording.

   This is the bubble you see and the bubble that ends up in the video: a
   screen recording captures whatever is on the screen, so the one you drag
   around is the one that gets recorded. Nothing is composited on top of it,
   which is what stops there being two.

   It is injected into each tab as you arrive there, and reads its position and
   size from storage, so it stays where you put it as you move around.
   ========================================================================== */
(function () {
  'use strict';

  if (window.__myloomBubble) { return; }

  var SIZES = { s: 0.18, m: 0.24, l: 0.32 };
  var place = { x: 0.04, y: 0.7, size: 'm', on: true };

  var host = document.createElement('div');
  host.id = 'myloom-bubble';
  host.title = 'Drag to move your camera';

  var frame = document.createElement('iframe');
  frame.src = chrome.runtime.getURL('bubble.html');
  frame.allow = 'camera';
  frame.setAttribute('scrolling', 'no');
  host.appendChild(frame);

  var ring = document.createElement('div');
  ring.className = 'ml-bubble-ring';
  host.appendChild(ring);

  document.documentElement.appendChild(host);
  window.__myloomBubble = host;

  /* --- Geometry ------------------------------------------------------------ */

  function diameter() {
    var basis = Math.min(window.innerHeight, window.innerWidth * 0.62);
    return Math.max(84, Math.min(340, Math.round((SIZES[place.size] || SIZES.m) * basis)));
  }

  /** Position is kept as a fraction of the free space, so a narrower tab puts
   *  the bubble in the same relative spot rather than off the edge. */
  function apply() {
    var size = diameter();
    host.style.width = size + 'px';
    host.style.height = size + 'px';
    host.style.left = Math.round(Math.max(0, Math.min(1, place.x)) * (window.innerWidth - size)) + 'px';
    host.style.top = Math.round(Math.max(0, Math.min(1, place.y)) * (window.innerHeight - size)) + 'px';
    host.style.display = place.on ? '' : 'none';
  }

  function tellFrame(message) {
    if (!frame.contentWindow) { return; }
    message.source = 'myloom-bubble';
    frame.contentWindow.postMessage(message, '*');
  }

  /* --- Dragging ------------------------------------------------------------ */

  var dragging = false;
  var grab = { dx: 0, dy: 0 };

  host.addEventListener('pointerdown', function (event) {
    dragging = true;
    host.classList.add('dragging');
    var box = host.getBoundingClientRect();
    grab.dx = event.clientX - box.left;
    grab.dy = event.clientY - box.top;
    host.setPointerCapture(event.pointerId);
    event.preventDefault();
    event.stopPropagation();
  });

  host.addEventListener('pointermove', function (event) {
    if (!dragging) { return; }
    var size = diameter();
    var freeX = Math.max(1, window.innerWidth - size);
    var freeY = Math.max(1, window.innerHeight - size);
    place.x = Math.max(0, Math.min(1, (event.clientX - grab.dx) / freeX));
    place.y = Math.max(0, Math.min(1, (event.clientY - grab.dy) / freeY));
    apply();
  });

  ['pointerup', 'pointercancel'].forEach(function (name) {
    host.addEventListener(name, function () {
      if (!dragging) { return; }
      dragging = false;
      host.classList.remove('dragging');
      // Save where it ended up, so the next tab — and the next recording —
      // start from the same place.
      chrome.runtime.sendMessage({ type: 'setBubble', x: place.x, y: place.y, final: true })
        .catch(function () { /* the recording is ending; nothing to save into */ });
    });
  });

  window.addEventListener('resize', apply);

  /* --- Orders from the extension ------------------------------------------- */

  function onMessage(message) {
    if (!message) { return; }
    if (message.type === 'bubblePlace') {
      if (typeof message.x === 'number') { place.x = message.x; place.y = message.y; }
      if (message.size) { place.size = message.size; }
      if (typeof message.on === 'boolean') { place.on = message.on; }
      apply();
      tellFrame({ type: 'camera', on: place.on });
    }
    if (message.type === 'teardown') { teardown(); }
  }

  function teardown() {
    chrome.runtime.onMessage.removeListener(onMessage);
    window.removeEventListener('resize', apply);
    tellFrame({ type: 'stop' });
    if (host.parentNode) { host.parentNode.removeChild(host); }
    delete window.__myloomBubble;
  }

  chrome.runtime.onMessage.addListener(onMessage);

  // Start where the last drag left it.
  chrome.storage.local.get('prefs').then(function (stored) {
    var prefs = stored.prefs || {};
    if (typeof prefs.bubbleX === 'number') { place.x = prefs.bubbleX; place.y = prefs.bubbleY; }
    if (prefs.bubbleSize) { place.size = prefs.bubbleSize; }
    place.on = prefs.cameraOn !== false;
    apply();
    tellFrame({ type: 'camera', on: place.on });
  }).catch(apply);

  apply();
}());
