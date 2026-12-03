/**
 * @file
 * Client-Side Media: prepares images chosen in upload fields before upload.
 *
 * A capturing listener on the document sees the file input's change event
 * before core's file.js does, holds it back while the images are processed,
 * puts the processed files into the input, and fires the event again for
 * core to validate and upload as usual. When anything here is unavailable or
 * fails, the original files go on unchanged and the server does the work.
 */

((Drupal, once) => {
  const csm = Drupal.clientSideMedia;
  const ATTRIBUTE = 'data-client-side-media';
  const BUSY = 'data-client-side-media-busy';
  const IMAGE_NAME = /\.(heic|heif|avif|jpe?g|png|webp|gif|bmp)$/i;

  /**
   * Change events this script fired itself, which pass straight through.
   */
  const ours = new WeakSet();

  /**
   * The latest selection per input; an older run stops when superseded.
   */
  const runs = new WeakMap();

  /**
   * Capabilities, once known, so unsupported browsers are never delayed.
   */
  let knownCapabilities = null;

  /**
   * Finds the element the status region is placed before.
   *
   * That is whatever the upload's AJAX response replaces, so the region
   * survives the replacement: the upload button's own AJAX wrapper, which
   * is the element's wrapper for a field, the whole field for a multiple-value
   * field (so every delta shares one region), and the whole form in Media
   * Library. Without an AJAX instance to ask, the wrapper is found by core's
   * naming: "ajax-wrapper", "ajax-wrapper--2" and so on, with a random suffix
   * when the form was itself built by AJAX, and "<field>-ajax-wrapper".
   *
   * @param {HTMLInputElement} input
   *   The file input.
   *
   * @return {HTMLElement}
   *   The anchor.
   */
  function anchorFor(input) {
    const managed = input.closest('.js-form-managed-file');
    const button =
      managed &&
      managed.querySelector('input[type="submit"][name$="_upload_button"]');
    const instance =
      button &&
      Drupal.ajax &&
      Array.isArray(Drupal.ajax.instances) &&
      Drupal.ajax.instances.find((item) => item && item.element === button);
    if (instance && typeof instance.wrapper === 'string') {
      let target = null;
      try {
        target = document.querySelector(instance.wrapper);
      } catch (e) {
        target = null;
      }
      if (target && target.contains(input) && target.parentNode) {
        return target;
      }
    }
    for (let el = input.parentElement; el; el = el.parentElement) {
      if (el.id && /(^|-)ajax-wrapper(--[\w-]+)?$/.test(el.id)) {
        return el;
      }
    }
    return managed || input;
  }

  /**
   * Finds or creates the status region for an upload field.
   *
   * One region per field, directly before its anchor: a multiple-value
   * field reuses it for every delta instead of gaining one per upload.
   *
   * @param {HTMLInputElement} input
   *   The file input.
   *
   * @return {{region: HTMLElement, progress: HTMLElement, list: HTMLElement, alert: HTMLElement}}
   *   The region and its parts.
   */
  function statusFor(input) {
    const anchor = anchorFor(input);
    let region = anchor.previousElementSibling;
    if (!region || !region.hasAttribute('data-client-side-media-status')) {
      region = document.createElement('div');
      region.className = 'client-side-media-status';
      region.setAttribute('data-client-side-media-status', '');
      // Screen readers hear progress and results through Drupal.announce(),
      // whose live region outlives the AJAX replacements around uploads;
      // errors use role="alert" here.
      region.innerHTML =
        '<p class="client-side-media-status__progress"></p>' +
        '<ul class="client-side-media-status__results"></ul>' +
        '<div class="client-side-media-status__alert" role="alert"></div>';
      anchor.parentNode.insertBefore(region, anchor);
    }
    return {
      region,
      progress: region.querySelector('.client-side-media-status__progress'),
      list: region.querySelector('.client-side-media-status__results'),
      alert: region.querySelector('.client-side-media-status__alert'),
    };
  }

  /**
   * Shows a translated sentence in an element.
   *
   * Drupal.t() returns HTML with each @placeholder escaped, file names
   * included, which is how Drupal.announce() reads it. Set as text instead,
   * a photo called "Tom & Jerry.jpg" would show as "Tom &amp; Jerry.jpg".
   *
   * @param {HTMLElement} element
   *   The element.
   * @param {string} markup
   *   The output of Drupal.t().
   */
  function show(element, markup) {
    element.innerHTML = markup;
  }

  /**
   * Shows an error in the field's alert area.
   *
   * @param {object} status
   *   From statusFor().
   * @param {Array<string>} messages
   *   The errors.
   */
  function showErrors(status, messages) {
    status.alert.textContent = '';
    if (!messages.length) {
      status.alert.classList.remove('messages', 'messages--error');
      return;
    }
    status.alert.classList.add('messages', 'messages--error');
    messages.forEach((message) => {
      const p = document.createElement('p');
      show(p, message);
      status.alert.appendChild(p);
    });
  }

  /**
   * Whether the field accepts HEIC files as they are.
   *
   * @param {object} settings
   *   The element settings.
   *
   * @return {boolean}
   *   TRUE when heic or heif is an allowed extension.
   */
  function acceptsHeic(settings) {
    return (settings.extensions || []).some((ext) =>
      ['heic', 'heif'].includes(ext),
    );
  }

  /**
   * Processes a selection and hands it back to core.
   *
   * @param {HTMLInputElement} input
   *   The file input.
   * @param {Array<File>} files
   *   The selected files.
   * @param {object} settings
   *   The element settings.
   */
  async function handleSelection(input, files, settings) {
    const run = (runs.get(input) || 0) + 1;
    runs.set(input, run);
    const current = () => runs.get(input) === run;
    const status = statusFor(input);
    const wrapper = input.closest('.js-form-managed-file') || input.parentNode;
    status.list.textContent = '';
    showErrors(status, []);
    input.setAttribute(BUSY, '');
    wrapper.setAttribute('aria-busy', 'true');

    const kept = [];
    const results = [];
    const errors = [];
    const summary = [];
    let replaced = false;
    for (let i = 0; i < files.length; i++) {
      const file = files[i];
      const progress =
        files.length > 1
          ? Drupal.t('Preparing @name (@current of @total)…', {
              '@name': file.name,
              '@current': i + 1,
              '@total': files.length,
            })
          : Drupal.t('Preparing @name…', { '@name': file.name });
      show(status.progress, progress);
      Drupal.announce(progress);
      let result;
      try {
        // One at a time: decoding several large photos at once is what runs
        // phones out of memory.
        // eslint-disable-next-line no-await-in-loop
        result = await csm.processWithDeadline(file, settings);
      } catch (error) {
        if (error.format === 'heif' && !acceptsHeic(settings)) {
          errors.push(
            Drupal.t('@name could not be converted. @advice', {
              '@name': file.name,
              '@advice':
                error instanceof csm.heif.HeicUnsupportedError
                  ? csm.heif.unsupportedMessage()
                  : Drupal.t('The photo may be damaged.'),
            }),
          );
          replaced = true;
          result = null;
        } else {
          result = { file, changed: false, reason: 'error' };
        }
      }
      if (!current()) {
        return;
      }
      if (result) {
        kept.push(result.file);
        results.push(result);
        replaced = replaced || result.changed;
        const sentence = csm.describe(result);
        if (sentence) {
          const item = document.createElement('li');
          show(item, sentence);
          status.list.appendChild(item);
          summary.push(sentence);
        }
      }
    }

    input.removeAttribute(BUSY);
    wrapper.removeAttribute('aria-busy');
    status.progress.textContent = '';
    showErrors(status, errors);
    if (summary.length) {
      Drupal.announce(summary.join(' '));
    }
    input.dispatchEvent(
      new CustomEvent('client-side-media:processed', {
        bubbles: true,
        detail: { results },
      }),
    );

    if (!kept.length) {
      input.value = '';
      return;
    }
    if (replaced) {
      const transfer = new DataTransfer();
      kept.forEach((file) => transfer.items.add(file));
      input.files = transfer.files;
    }
    const change = new Event('change', { bubbles: true });
    ours.add(change);
    input.dispatchEvent(change);
  }

  document.addEventListener(
    'change',
    (event) => {
      const input = event.target;
      if (
        ours.has(event) ||
        !(input instanceof HTMLInputElement) ||
        input.type !== 'file' ||
        !input.hasAttribute(ATTRIBUTE) ||
        !input.files ||
        !input.files.length
      ) {
        return;
      }
      if (knownCapabilities && !knownCapabilities.supported) {
        return;
      }
      const files = Array.from(input.files);
      if (
        !files.some(
          (file) =>
            !file.type ||
            file.type.startsWith('image/') ||
            IMAGE_NAME.test(file.name),
        )
      ) {
        return;
      }
      let settings;
      try {
        settings = JSON.parse(input.getAttribute(ATTRIBUTE));
      } catch (e) {
        return;
      }
      // Hold the event back from core until the files are ready.
      event.stopImmediatePropagation();
      handleSelection(input, files, settings).catch(() => {
        // Anything unexpected: let the originals go through to the server.
        input.removeAttribute(BUSY);
        (
          input.closest('.js-form-managed-file') || input.parentNode
        ).removeAttribute('aria-busy');
        const change = new Event('change', { bubbles: true });
        ours.add(change);
        input.dispatchEvent(change);
      });
    },
    true,
  );

  document.addEventListener(
    'submit',
    (event) => {
      const form = event.target;
      if (form instanceof HTMLFormElement && form.querySelector(`[${BUSY}]`)) {
        event.preventDefault();
        event.stopImmediatePropagation();
        const input = form.querySelector(`[${BUSY}]`);
        showErrors(statusFor(input), [
          Drupal.t(
            'Images are still being prepared. Save again once they have uploaded.',
          ),
        ]);
      }
    },
    true,
  );

  /**
   * Starts capability detection as soon as an upload field is on the page.
   *
   * @type {Drupal~behavior}
   *
   * @prop {Drupal~behaviorAttach} attach
   *   Detects capabilities once.
   */
  Drupal.behaviors.clientSideMedia = {
    attach(context) {
      if (once('client-side-media', `input[${ATTRIBUTE}]`, context).length) {
        csm.capabilities().then((caps) => {
          knownCapabilities = caps;
          if (!caps.supported && window.console) {
            window.console.info(
              `Client-Side Media: ${caps.reason}; uploads are processed on the server.`,
            );
          }
        });
      }
    },
  };
})(Drupal, once);
