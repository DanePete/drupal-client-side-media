/**
 * @file
 * Client-Side Media: reports what the current browser can do.
 */

((Drupal, once) => {
  const csm = Drupal.clientSideMedia;

  /**
   * Whether the platform offers an HEVC decoder for HEIC photos.
   *
   * @return {Promise<boolean>}
   *   TRUE when WebCodecs offers HEVC decoding.
   */
  async function hevcDecoding() {
    if (!window.isSecureContext || !window.VideoDecoder) {
      return false;
    }
    try {
      const support = await window.VideoDecoder.isConfigSupported({
        codec: 'hvc1.1.6.L93.B0',
      });
      return support.supported === true;
    } catch (e) {
      return false;
    }
  }

  /**
   * Lists the results in the report element.
   *
   * @param {HTMLElement} report
   *   The report element.
   * @param {object} caps
   *   From Drupal.clientSideMedia.capabilities().
   * @param {boolean} hevc
   *   Whether HEVC decoding is offered.
   */
  function render(report, caps, hevc) {
    const yes = Drupal.t('Yes');
    const no = Drupal.t('No');
    const rows = [
      [
        Drupal.t('Resize, turn upright and remove metadata'),
        caps.supported ? yes : `${no} (${caps.reason})`,
      ],
      [Drupal.t('Write WebP'), caps.formats.webp ? yes : no],
      [
        Drupal.t('Write AVIF'),
        caps.formats.avif
          ? yes
          : Drupal.t(
              'No: needs HTTPS and a browser with an AV1 encoder, such as Chrome, Edge or Firefox on a computer',
            ),
      ],
      [
        Drupal.t('Convert HEIC photos'),
        hevc
          ? Drupal.t('Yes, with the operating system’s HEVC decoder')
          : Drupal.t(
              'Only where the browser reads HEIC itself (Safari); otherwise needs HTTPS and an HEVC decoder',
            ),
      ],
    ];
    const list = document.createElement('dl');
    list.className = 'client-side-media-capabilities__list';
    rows.forEach(([label, value]) => {
      const dt = document.createElement('dt');
      dt.textContent = label;
      const dd = document.createElement('dd');
      dd.textContent = value;
      list.append(dt, dd);
    });
    report.textContent = '';
    report.appendChild(list);
  }

  /**
   * Fills the capability report on the settings page.
   *
   * @type {Drupal~behavior}
   *
   * @prop {Drupal~behaviorAttach} attach
   *   Runs the checks and lists the results.
   */
  Drupal.behaviors.clientSideMediaCapabilities = {
    attach(context) {
      once(
        'client-side-media-capabilities',
        '[data-client-side-media-capabilities]',
        context,
      ).forEach((report) => {
        report.textContent = Drupal.t('Checking this browser…');
        Promise.all([csm.capabilities(), hevcDecoding()]).then(([caps, hevc]) =>
          render(report, caps, hevc),
        );
      });
    },
  };
})(Drupal, once);
