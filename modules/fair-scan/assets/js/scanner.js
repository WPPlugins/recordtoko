/**
 * Rear camera + QR decoding. Uses the browser's BarcodeDetector when it has
 * one (Chrome/Android); iOS Safari has none, so jsQR (vendored, loaded as a
 * classic script → window.jsQR) decodes a centre crop of the video ~8× a second.
 */

const INTERVAL_MS = 120;
const CROP_MAX = 640;

export function createScanner(video, onText) {
  let stream = null;
  let timer = 0;
  let paused = false;
  let detector = null;
  let busy = false;
  let starting = null;
  let wanted = false;
  const canvas = document.createElement('canvas');
  const ctx = canvas.getContext('2d', { willReadFrequently: true });

  /** Two quick taps share one start; a stop while starting releases the camera (review minor 20-11). */
  function start() {
    wanted = true;
    if (stream) return Promise.resolve();
    if (!starting) starting = open().finally(() => { starting = null; });
    return starting;
  }

  async function open() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      throw new Error('getUserMedia unavailable (HTTPS needed)');
    }
    if ('BarcodeDetector' in self) {
      try {
        const formats = await self.BarcodeDetector.getSupportedFormats();
        if (formats.includes('qr_code')) detector = new self.BarcodeDetector({ formats: ['qr_code'] });
      } catch (e) {
        detector = null;
      }
    }
    const got = await navigator.mediaDevices.getUserMedia({
      audio: false,
      video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
    });
    if (!wanted) {
      got.getTracks().forEach((track) => track.stop());
      return;
    }
    stream = got;
    video.setAttribute('playsinline', '');
    video.muted = true;
    video.srcObject = stream;
    await video.play();
    paused = false;
    timer = setInterval(tick, INTERVAL_MS);
  }

  function stop() {
    wanted = false;
    clearInterval(timer);
    timer = 0;
    if (stream) stream.getTracks().forEach((track) => track.stop());
    stream = null;
    video.srcObject = null;
  }

  async function tick() {
    if (paused || busy || !stream || video.readyState < 2) return;
    busy = true;
    try {
      const text = detector ? await detect() : decode();
      if (text && !paused) onText(text);
    } finally {
      busy = false;
    }
  }

  async function detect() {
    try {
      const codes = await detector.detect(video);
      return codes.length ? codes[0].rawValue : '';
    } catch (e) {
      detector = null; // fall back to jsQR from now on
      return '';
    }
  }

  function decode() {
    if (typeof self.jsQR !== 'function') return '';
    const vw = video.videoWidth;
    const vh = video.videoHeight;
    if (!vw || !vh) return '';
    const side = Math.min(vw, vh);
    const size = Math.min(side, CROP_MAX);
    canvas.width = size;
    canvas.height = size;
    ctx.drawImage(video, (vw - side) / 2, (vh - side) / 2, side, side, 0, 0, size, size);
    const img = ctx.getImageData(0, 0, size, size);
    const code = self.jsQR(img.data, size, size, { inversionAttempts: 'dontInvert' });
    return code ? code.data : '';
  }

  return {
    start,
    stop,
    pause() { paused = true; },
    resume() { paused = false; },
    get running() { return !!stream; },
  };
}
