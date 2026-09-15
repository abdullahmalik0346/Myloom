/* ==========================================================================
   MyLoom — the live camera inside the on-page bubble.

   This runs in an iframe on the extension's own origin, which is the whole
   point: the camera permission belongs to the extension, so no site has to be
   asked for it. The page around it only sizes and moves the frame; it never
   touches the stream.
   ========================================================================== */
(function () {
  'use strict';

  var video = document.getElementById('cam');
  var fallback = document.getElementById('fallback');
  var stream = null;

  function stop() {
    if (!stream) { return; }
    stream.getTracks().forEach(function (track) { track.stop(); });
    stream = null;
    video.srcObject = null;
  }

  /**
   * Open the camera, with a few goes at it.
   *
   * The first attempt often fails the instant a page loads — the device can
   * still be held by whatever used it last, or not yet enumerated in a fresh
   * renderer — and giving up there leaves an empty circle in the recording for
   * no good reason. Measured in this extension: attempt one failed, a retry a
   * moment later succeeded.
   */
  function start(attempt) {
    if (stream) { return Promise.resolve(true); }
    attempt = attempt || 1;
    return navigator.mediaDevices.getUserMedia({
      video: { width: { ideal: 640 }, height: { ideal: 640 }, facingMode: 'user' },
      audio: false
    }).then(function (got) {
      stream = got;
      video.srcObject = stream;
      video.classList.remove('hidden');
      fallback.classList.remove('show');
      return video.play().then(function () { return true; });
    }).catch(function (error) {
      var blocked = error.name === 'NotAllowedError';
      if (!blocked && attempt < 6) {
        return new Promise(function (resolve) {
          setTimeout(function () { resolve(start(attempt + 1)); }, 300 * attempt);
        });
      }
      // Out of goes. Say what happened rather than showing a black circle, and
      // let a click try again — the camera may have been freed since.
      video.classList.add('hidden');
      fallback.classList.add('show');
      fallback.textContent = blocked ? 'Camera blocked' : 'No camera — click to retry';
      return false;
    });
  }

  fallback.addEventListener('click', function () {
    fallback.textContent = 'Trying…';
    start();
  });

  // The content script speaks to this frame by postMessage; it cannot reach in
  // and it does not need to.
  window.addEventListener('message', function (event) {
    var data = event.data;
    if (!data || data.source !== 'myloom-bubble') { return; }
    if (data.type === 'camera') {
      if (data.on === false) { stop(); video.classList.add('hidden'); }
      else { start(); }
    }
    if (data.type === 'stop') { stop(); }
  });

  window.addEventListener('pagehide', stop);
  start();
}());
