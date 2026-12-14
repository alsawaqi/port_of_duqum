/* Phone camera and image decoding for the authenticated gate-pass scan page. */
(function () {
    'use strict';

    function init() {
        const panel = document.getElementById('gp-phone-scanner');
        const trigger = document.getElementById('btn_scan_phone');
        if (!panel || !trigger) return;

        const messages = JSON.parse(panel.dataset.messages);
        let video = document.getElementById('gp-phone-video');
        const preview = document.getElementById('gp-phone-preview');
        const status = document.getElementById('gp-phone-status');
        const error = document.getElementById('gp-phone-error');
        const startButton = document.getElementById('gp-phone-start');
        const closeButton = document.getElementById('gp-phone-close');
        const fileInput = document.getElementById('gp-phone-file');
        const cameraField = document.getElementById('gp-phone-camera-field');
        const cameraSelect = document.getElementById('gp-phone-camera');
        let modulePromise = null;
        let scanner = null;
        let generation = 0;
        let cameraId = 'environment';
        const disposed = new WeakSet();

        function loadScanner() {
            if (!modulePromise) {
                modulePromise = import(panel.dataset.scannerUrl).then(function (module) {
                    return module.default;
                }).catch(function () {
                    modulePromise = null;
                    throw new Error('scanner_load_failed');
                });
            }
            return modulePromise;
        }

        function dispose(instance) {
            if (!instance) return;
            // A pending permission request can finish after Close was pressed.
            if (!disposed.has(instance)) {
                disposed.add(instance);
                instance.destroy();
                // destroy() hides its overlay but leaves the animated element
                // in the DOM. Remove this instance's overlay on every stop.
                if (instance.$overlay) {
                    if (typeof instance.$overlay.getAnimations === 'function') {
                        instance.$overlay.getAnimations({ subtree: true }).forEach(function (animation) { animation.cancel(); });
                    }
                    instance.$overlay.remove();
                }
            }
            const stream = instance.$video.srcObject;
            if (stream && typeof stream.getTracks === 'function') {
                stream.getTracks().forEach(function (track) { track.stop(); });
            }
            instance.$video.srcObject = null;
        }

        function stop() {
            generation++;
            const previous = scanner;
            scanner = null;
            dispose(previous);
            preview.hidden = true;
            cameraField.hidden = true;
            startButton.disabled = false;
            fileInput.disabled = false;
        }

        function showError(message) {
            status.textContent = '';
            error.textContent = message;
            error.hidden = false;
        }

        function close(restoreFocus) {
            stop();
            panel.hidden = true;
            trigger.setAttribute('aria-expanded', 'false');
            fileInput.value = '';
            if (restoreFocus) trigger.focus();
        }

        function decoded(text, run) {
            if (run !== generation || panel.hidden || !text) return;
            close(false);
            panel.dispatchEvent(new CustomEvent('gate-pass-qr-decoded', {
                bubbles: true, detail: { text: text }
            }));
        }

        function cameraError(reason) {
            const name = reason && reason.name;
            if (name === 'NotAllowedError' || name === 'PermissionDeniedError' || name === 'SecurityError') return messages.denied;
            if (name === 'NotFoundError' || name === 'DevicesNotFoundError') return messages.missing;
            if (name === 'NotReadableError' || name === 'TrackStartError') return messages.busy;
            if (reason && reason.message === 'scanner_load_failed') return messages.load_failed;
            // qr-scanner may return a string after trying several cameras.
            if (/camera not found/i.test(String(reason))) return messages.failed;
            return messages.failed;
        }

        async function start() {
            stop();
            const run = generation;
            error.hidden = true;
            panel.dispatchEvent(new CustomEvent('gate-pass-qr-starting', { bubbles: true }));
            if (!window.isSecureContext) {
                showError(messages.https);
                return;
            }
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                showError(messages.unsupported);
                return;
            }
            startButton.disabled = true;
            status.textContent = messages.starting;
            let instance = null;
            try {
                const QrScanner = await loadScanner();
                if (run !== generation || panel.hidden) return;
                // Each instance owns a video element. The library's delayed
                // shutdown must never stop a new/reopened camera's stream.
                const nextVideo = video.cloneNode(false);
                video.replaceWith(nextVideo);
                video = nextVideo;
                preview.hidden = false;
                instance = new QrScanner(video, function (result) {
                    decoded(result.data, run);
                }, {
                    preferredCamera: cameraId,
                    maxScansPerSecond: 10,
                    highlightScanRegion: true,
                    highlightCodeOutline: true,
                    returnDetailedScanResult: true
                });
                scanner = instance;
                await instance.start();
                if (run !== generation || panel.hidden || document.hidden) {
                    dispose(instance);
                    return;
                }
                status.textContent = messages.ready;
                preview.scrollIntoView({ block: 'nearest' });
                const cameras = await QrScanner.listCameras();
                if (run !== generation) return;
                const settings = video.srcObject && video.srcObject.getVideoTracks()[0].getSettings();
                cameraSelect.replaceChildren();
                cameras.forEach(function (camera, index) {
                    const option = document.createElement('option');
                    option.value = camera.id;
                    option.textContent = camera.label || (messages.camera_label + ' ' + (index + 1));
                    option.selected = settings && settings.deviceId === camera.id;
                    cameraSelect.appendChild(option);
                });
                cameraField.hidden = cameras.length < 2;
            } catch (reason) {
                let message = cameraError(reason);
                // The decoder can collapse camera failures into a string.
                // Where supported, distinguish denied access without a new prompt.
                if (message === messages.failed && navigator.permissions && navigator.permissions.query) {
                    try {
                        const permission = await navigator.permissions.query({ name: 'camera' });
                        if (permission.state === 'denied') message = messages.denied;
                    } catch (_) { /* Camera permission queries are not supported by every browser. */ }
                }
                if (run !== generation) {
                    // Stop a stream that resolved after the user left the panel.
                    dispose(instance);
                    return;
                }
                stop();
                showError(message);
            }
        }

        trigger.addEventListener('click', function () {
            if (!panel.hidden) {
                close(true);
                return;
            }
            panel.hidden = false;
            trigger.setAttribute('aria-expanded', 'true');
            panel.scrollIntoView({ block: 'nearest' });
            closeButton.focus({ preventScroll: true });
            start();
        });
        startButton.addEventListener('click', start);
        closeButton.addEventListener('click', function () { close(true); });
        cameraSelect.addEventListener('change', function () {
            cameraId = cameraSelect.value;
            start();
        });
        panel.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') close(true);
        });
        fileInput.addEventListener('change', async function () {
            const file = fileInput.files[0];
            if (!file) return;
            stop();
            panel.dispatchEvent(new CustomEvent('gate-pass-qr-starting', { bubbles: true }));
            const run = generation;
            error.hidden = true;
            if (file.size > 15 * 1024 * 1024) {
                showError(messages.image_large);
                fileInput.value = '';
                return;
            }
            status.textContent = messages.reading;
            fileInput.disabled = true;
            startButton.disabled = true;
            try {
                const QrScanner = await loadScanner();
                if (run !== generation || panel.hidden) return;
                const result = await QrScanner.scanImage(file, { returnDetailedScanResult: true });
                decoded(result.data, run);
            } catch (reason) {
                if (run === generation) showError(reason && reason.message === 'scanner_load_failed' ? messages.load_failed : messages.image_failed);
            } finally {
                if (run === generation) {
                    fileInput.value = '';
                    fileInput.disabled = false;
                    startButton.disabled = false;
                }
            }
        });
        document.addEventListener('visibilitychange', function () {
            if (document.hidden && !panel.hidden) {
                stop();
                status.textContent = messages.paused;
                error.hidden = true;
            }
        });
        window.addEventListener('pagehide', function () { close(false); });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
}());
