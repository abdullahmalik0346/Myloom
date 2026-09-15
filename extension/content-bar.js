/* Floating control bar shown on the page while recording.
   Injected on demand; removes itself when the recording ends. */
(function () {
  if (window.__myloomBar) { return; }

  var bar = document.createElement('div');
  bar.id = 'myloom-bar';
  bar.setAttribute('role', 'status');

  var dot = document.createElement('span');
  dot.className = 'ml-dot';
  var time = document.createElement('span');
  time.className = 'ml-time';
  time.textContent = '0:00';
  var note = document.createElement('span');
  note.className = 'ml-note';

  /*
   * Moving the camera bubble mid-recording.
   *
   * The obvious thing — a draggable bubble sitting on the page — cannot work
   * for a screen recording. The bubble is drawn into the recorded frame, and a
   * page can only place things inside the browser window, so an on-page bubble
   * would land somewhere else entirely in the picture and you would see two of
   * them. What a page can do is offer a map of the frame: drag on this and the
   * real bubble follows, live, while the recording runs.
   */
  var pad = document.createElement('div');
  pad.className = 'ml-pad';
  pad.hidden = true;
  var padDot = document.createElement('div');
  padDot.className = 'ml-pad-dot';
  padDot.textContent = '🎥';
  pad.appendChild(padDot);

  var bubble = document.createElement('button');
  bubble.className = 'ml-bubble';
  bubble.title = 'Move the camera bubble';
  bubble.textContent = '✥';
  bubble.hidden = true;

  var hideTimer = null;
  function showPad(show) {
    pad.hidden = !show;
    bubble.classList.toggle('on', show);
    clearTimeout(hideTimer);
  }
  bubble.addEventListener('click', function () { showPad(pad.hidden); });

  function placeDot(x, y) {
    padDot.style.left = (x * 100) + '%';
    padDot.style.top = (y * 100) + '%';
  }
  placeDot(0.04, 0.96);

  var dragging = false;
  var lastSent = 0;
  function pointTo(event, final) {
    var box = pad.getBoundingClientRect();
    var x = Math.max(0, Math.min(1, (event.clientX - box.left) / box.width));
    var y = Math.max(0, Math.min(1, (event.clientY - box.top) / box.height));
    placeDot(x, y);
    // Throttled while dragging so the bubble keeps up without flooding the
    // worker; the last one is marked final and is the one that gets saved.
    var now = Date.now();
    if (final || now - lastSent > 70) {
      lastSent = now;
      chrome.runtime.sendMessage({ type: 'setBubble', x: x, y: y, final: !!final });
    }
  }

  pad.addEventListener('pointerdown', function (event) {
    dragging = true;
    pad.setPointerCapture(event.pointerId);
    clearTimeout(hideTimer);
    pointTo(event, false);
    event.preventDefault();
  });
  pad.addEventListener('pointermove', function (event) {
    if (dragging) { pointTo(event, false); }
  });
  ['pointerup', 'pointercancel'].forEach(function (name) {
    pad.addEventListener(name, function (event) {
      if (!dragging) { return; }
      dragging = false;
      pointTo(event, true);
      // Tidy itself away: the bar is inside the picture, and so is this.
      hideTimer = setTimeout(function () { showPad(false); }, 2000);
    });
  });

  // Drop the camera without ending the recording.
  var cameraOn = true;
  var camera = document.createElement('button');
  camera.className = 'ml-camera';
  camera.title = 'Turn the camera bubble off or on';
  camera.textContent = '🎥';
  camera.hidden = true;
  camera.addEventListener('click', function () {
    cameraOn = !cameraOn;
    camera.textContent = cameraOn ? '🎥' : '🚫';
    camera.classList.toggle('off', !cameraOn);
    chrome.runtime.sendMessage({ type: 'setCamera', on: cameraOn });
  });

  var pause = document.createElement('button');
  pause.textContent = 'Pause';
  pause.addEventListener('click', function () {
    chrome.runtime.sendMessage({ type: 'pause' });
  });

  var stop = document.createElement('button');
  stop.className = 'ml-stop';
  stop.textContent = 'Stop & save';
  stop.addEventListener('click', function () {
    stop.disabled = true;
    stop.textContent = 'Saving…';
    chrome.runtime.sendMessage({ type: 'stop' });
  });

  bar.append(dot, time, camera, bubble, pause, stop, note, pad);
  document.documentElement.appendChild(bar);
  window.__myloomBar = bar;

  function format(seconds) {
    return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
  }

  function teardown() {
    chrome.runtime.onMessage.removeListener(onMessage);
    if (bar.parentNode) { bar.parentNode.removeChild(bar); }
    delete window.__myloomBar;
  }

  function onMessage(message) {
    if (!message) { return; }
    if (message.type === 'tick') { time.textContent = format(message.seconds); }
    if (message.type === 'upload' && typeof message.sent === 'number') {
      var mb = message.sent / (1024 * 1024);
      note.textContent = 'Uploaded ' + (mb < 1 ? Math.round(message.sent / 1024) + ' KB' : mb.toFixed(1) + ' MB') +
        (message.pending ? ' · ' + message.pending + ' queued' : '');
    }
    // A bubble you can see on the page is dragged directly; the map is only
    // for the case where the bubble is painted into the picture instead.
    if (message.type === 'bubblePlace') {
      bubble.hidden = true;
      showPad(false);
    }
    if (message.type === 'bubble') {
      bubble.hidden = false;
      if (typeof message.x === 'number') {
        placeDot(message.x, message.y);
      } else if (message.corner) {
        placeDot(message.corner.indexOf('l') >= 0 ? 0.04 : 0.96,
          message.corner.indexOf('t') >= 0 ? 0.04 : 0.96);
      }
    }
    if (message.type === 'camera') {
      cameraOn = message.on !== false;
      camera.textContent = cameraOn ? '🎥' : '🚫';
      camera.classList.toggle('off', !cameraOn);
      camera.hidden = false;
    }
    if (message.type === 'state') {
      bar.classList.toggle('paused', message.status === 'paused');
      pause.textContent = message.status === 'paused' ? 'Resume' : 'Pause';
      if (message.status === 'finishing') {
        pause.disabled = true;
        stop.disabled = true;
        stop.textContent = 'Saving…';
      }
    }
    if (message.type === 'teardown') { clearTimeout(hideTimer); teardown(); }
  }

  chrome.runtime.onMessage.addListener(onMessage);
})();
