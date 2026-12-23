// Scan a barcode with the device camera (phones, tablets, laptops without a USB scanner).
// Uses the browser's BarcodeDetector (Chrome, Edge, Opera, Android). Where it is missing the
// cashier is told to type the code instead — nothing is sent anywhere, it all runs on the device.
import { useEffect, useRef, useState } from 'react';
import { Modal } from './kit';
import { Alert, Button } from './ui';

const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'qr_code', 'itf'];
export const cameraScanSupported = () => typeof window !== 'undefined' && 'BarcodeDetector' in window && !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia);

export default function CameraScan({ open, onClose, onCode, continuous = false }) {
  const video = useRef(null);
  const [error, setError] = useState(null);
  const [lastCode, setLastCode] = useState(null);

  useEffect(() => {
    if (!open) return undefined;
    setError(null); setLastCode(null);
    if (!cameraScanSupported()) { setError('This browser cannot read barcodes with the camera. Use Chrome, Edge or Opera, or type the code.'); return undefined; }
    let stream = null; let timer = null; let stopped = false; let recent = { code: null, at: 0 };
    (async () => {
      try {
        const supported = await window.BarcodeDetector.getSupportedFormats().catch(() => FORMATS);
        const detector = new window.BarcodeDetector({ formats: FORMATS.filter((f) => supported.includes(f)) });
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
        if (stopped) { stream.getTracks().forEach((t) => t.stop()); return; }
        video.current.srcObject = stream;
        await video.current.play();
        const tick = async () => {
          if (stopped) return;
          try {
            const codes = await detector.detect(video.current);
            const c = codes[0] && codes[0].rawValue;
            if (c && !(c === recent.code && Date.now() - recent.at < 1500)) {
              recent = { code: c, at: Date.now() };
              setLastCode(c);
              if (navigator.vibrate) navigator.vibrate(60);
              onCode(c);
              if (!continuous) { onClose(); return; }
            }
          } catch { /* frame not ready */ }
          timer = setTimeout(tick, 250);
        };
        tick();
      } catch (e) {
        setError(e && e.name === 'NotAllowedError' ? 'Camera permission was refused. Allow the camera for this site and try again.' : 'No camera could be opened on this device.');
      }
    })();
    return () => { stopped = true; clearTimeout(timer); if (stream) stream.getTracks().forEach((t) => t.stop()); };
  }, [open]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <Modal open={open} onClose={onClose} title="Scan with camera" subtitle="Hold the barcode inside the frame." footer={<Button variant="outline" onClick={onClose}>Done</Button>}>
      {error ? <Alert>{error}</Alert> : (
        <div className="relative overflow-hidden rounded-lg bg-black">
          <video ref={video} className="h-72 w-full object-cover" muted playsInline />
          <div className="pointer-events-none absolute inset-x-8 top-1/2 h-24 -translate-y-1/2 rounded-lg border-2 border-accent" />
        </div>
      )}
      {lastCode && <p className="mt-2 text-center text-sm text-gray-600">Last scanned: <b className="font-mono">{lastCode}</b></p>}
    </Modal>
  );
}
