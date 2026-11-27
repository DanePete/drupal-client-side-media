/**
 * @file
 * Client-Side Media: prepares images dropped or pasted into CKEditor 5.
 *
 * CKEditor 5 uploads images through its FileRepository plugin: each file
 * gets a loader, and the loader hands its file to the upload adapter (core's
 * DrupalImageUploadAdapter). The file is prepared between the two, so the
 * editor's preview and the upload both get the processed image. Anything
 * unavailable or failing leaves the original file in place, and the server
 * applies the same settings to it.
 */

((Drupal, drupalSettings) => {
  const csm = Drupal.clientSideMedia;
  const WRAPPED = Symbol('clientSideMedia');

  /**
   * Extensions for CKEditor's image types (IANA image subtypes).
   */
  const EXTENSIONS = {
    jpeg: ['jpg', 'jpeg'],
    png: ['png'],
    gif: ['gif'],
    webp: ['webp'],
    avif: ['avif'],
    bmp: ['bmp'],
  };

  /**
   * The processing settings for one editor, or null.
   *
   * @param {object} editor
   *   A CKEditor 5 instance.
   *
   * @return {object|null}
   *   The element settings, as for an upload field.
   */
  function settingsFor(editor) {
    const element = editor.sourceElement;
    const formatId =
      element && element.getAttribute('data-editor-active-text-format');
    const formats =
      (drupalSettings.editor && drupalSettings.editor.formats) || {};
    const format = formatId && formats[formatId];
    if (!format || !format.clientSideMedia) {
      return null;
    }
    const settings = { ...format.clientSideMedia };
    if (!settings.extensions || !settings.extensions.length) {
      // Only formats the editor's upload accepts may be written.
      let types = [];
      try {
        types = editor.config.get('image.upload.types') || [];
      } catch (e) {
        types = [];
      }
      settings.extensions = types.flatMap((type) => EXTENSIONS[type] || []);
    }
    return settings;
  }

  /**
   * Prepares one file, or returns it unchanged.
   *
   * @param {File} file
   *   The file the editor received.
   * @param {object} settings
   *   The element settings.
   *
   * @return {Promise<File>}
   *   The file to upload.
   */
  async function prepare(file, settings) {
    if (!(file instanceof window.Blob)) {
      return file;
    }
    try {
      const caps = await csm.capabilities();
      if (!caps.supported) {
        return file;
      }
      Drupal.announce(Drupal.t('Preparing @name…', { '@name': file.name }));
      const result = await csm.processWithDeadline(file, settings);
      const sentence = csm.describe(result);
      if (sentence) {
        Drupal.announce(sentence);
      }
      return result.file;
    } catch (e) {
      return file;
    }
  }

  /**
   * Routes an editor's uploads through prepare().
   *
   * @param {object} editor
   *   A CKEditor 5 instance.
   */
  function connect(editor) {
    if (!editor || !editor.plugins || editor[WRAPPED]) {
      return;
    }
    const settings = settingsFor(editor);
    if (!settings || !editor.plugins.has('FileRepository')) {
      return;
    }
    const repository = editor.plugins.get('FileRepository');
    const create = repository.createUploadAdapter;
    if (typeof create !== 'function') {
      return;
    }
    editor[WRAPPED] = true;
    repository.createUploadAdapter = (loader) => {
      // A loader keeps its file in a promise that both the preview and the
      // upload read. Its shape is CKEditor's own, so it is checked first;
      // if it ever changes, uploads simply go up unprocessed.
      const wrapper = loader && loader._filePromiseWrapper;
      if (
        wrapper &&
        wrapper.promise &&
        typeof wrapper.promise.then === 'function'
      ) {
        wrapper.promise = wrapper.promise.then((file) =>
          prepare(file, settings),
        );
      }
      return create.call(repository, loader);
    };
  }

  /**
   * Connects every CKEditor 5 instance, present and future.
   *
   * @type {Drupal~behavior}
   *
   * @prop {Drupal~behaviorAttach} attach
   *   Wraps the instance registry once, and connects existing editors.
   */
  Drupal.behaviors.clientSideMediaEditor = {
    attach() {
      const instances = Drupal.CKEditor5Instances;
      if (!instances || typeof instances.set !== 'function') {
        return;
      }
      if (!instances[WRAPPED]) {
        instances[WRAPPED] = true;
        const set = instances.set.bind(instances);
        instances.set = (id, editor) => {
          connect(editor);
          return set(id, editor);
        };
      }
      instances.forEach((editor) => connect(editor));
    },
  };
})(Drupal, drupalSettings);
