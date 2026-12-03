# Client-Side Media

Resizes, cleans and converts images in the editor's browser before they are
uploaded, with a server fallback for JPEG, PNG and WebP.

- Project page: https://www.drupal.org/project/client_side_media
- Issues: https://www.drupal.org/project/issues/client_side_media


## Table of contents

- Introduction
- Requirements
- Installation
- Configuration
- Usage
- Browser support
- Compatibility
- Known limitations
- Architecture
- Libraries and licensing
- API
- Troubleshooting
- FAQ
- Maintainers


## Introduction

Client-Side Media prepares images in the editor's browser before they are
uploaded. It scales them down to a maximum size, turns iPhone HEIC photos
into JPEG, WebP or AVIF where the browser can decode them, rotates sideways
photos upright, and removes GPS coordinates and other camera data. Uploads
are smaller and faster, and the server does not have to decode photos the
browser has already prepared.

For JPEG, PNG and WebP, the browser's work is an optimization, not a
requirement. When a browser cannot do the work, has scripts turned off, or
a request skips the browser altogether (a JSON:API, REST or CKEditor upload
from a script or a decoupled front end), the original is uploaded and the
server applies the same rules within a memory budget:

- It removes metadata from JPEG, PNG and WebP by walking the file's
  structure, without decoding the picture.
- It turns photos upright and scales them down only when the pixel count,
  read from the file's header, fits the budget: 40 megapixels by default,
  and never more than what is left of PHP's memory limit. A larger image is
  kept at its size with its orientation tag, and the editor is told.
- Animated images are never decoded, so they are never flattened.

HEIC is the exception: there is **no server fallback for HEIC**, because
PHP's GD cannot read it. A HEIC photo is converted only by a browser that
can decode it (Safari with its own decoder; Chrome or Edge over HTTPS where
the operating system provides an HEVC decoder). Other browsers refuse it
with a message that says what to do instead, such as uploading a JPEG; a
file field that accepts HEIC gets the photo unconverted. HEIC conversion was
not verified in Safari, or in Chrome or Edge with an HEVC decoder, for this
release; see Known limitations.

Every upload is still validated by the server exactly as before: this
module never relaxes a check and never adds a violation. HEIC, AVIF and GIF
metadata is removed only when the browser converts or re-encodes the file.

It works with core's file and image widgets, every contrib widget built on
them (crop and focal point widgets, for example), Media Library uploads,
and images dropped or pasted into CKEditor 5. It uses only the browser's own
APIs: no library to download, no WebAssembly, and no cross-origin isolation
headers.


## Requirements

- Drupal 11.3 or later, or Drupal 12.
- PHP 8.3 or later, with GD (core's default image toolkit).
- Core's File and Image modules. Media Library is supported when installed.
- HTTPS for AVIF output, and for HEIC conversion in browsers other than
  Safari. Both use WebCodecs, which browsers offer only on secure origins.
  Safari reads HEIC with its own decoder, which works over plain HTTP too.
  Resizing, rotation and metadata removal work over plain HTTP everywhere.


## Installation

Install as you would normally install a contributed Drupal module. For further
information, see
[Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules).

```
composer require drupal/client_side_media
drush en client_side_media
```

Once installed, uploads to every image field are processed with the
defaults below. File fields are left alone until you set one up.


## Configuration

### Site defaults

Configuration » Media » Client-Side Media
(`/admin/config/media/client-side-media`, permission *Administer
Client-Side Media*):

| Setting | Default | What it does |
|---|---|---|
| Process uploads to image fields | On | Applies the defaults to every image field without settings of its own. |
| Maximum dimensions | 2560 × 2560 | Larger images are scaled down to fit. 0 means no limit on that side. This matches WordPress's `big_image_size_threshold`. |
| Save images as | Keep the original format | Or JPEG, WebP or AVIF. HEIC always becomes JPEG when keeping the original format. |
| Quality | 82 | For JPEG, WebP and AVIF. The same default as WordPress. |
| Remove location and other metadata | On | Removes GPS, EXIF, XMP, IPTC, comments, embedded thumbnails (the JFIF header's own included), extra images, Content Credentials (C2PA) and any other PNG or WebP chunk that is not needed to show the picture, and turns sideways photos upright. |
| Convert HEIC and HEIF photos | On | Converts in the browser, with Safari's own decoder or, over HTTPS, the operating system's HEVC decoder. The server cannot convert HEIC, so a browser that cannot decode it refuses the photo with a message. |
| Process images uploaded through CKEditor 5 | On | Images dropped or pasted into a CKEditor 5 text editor get the defaults, within the editor's own maximum dimensions. |
| Largest image the server turns upright or resizes (under *Server*) | 40 megapixels | For uploads the browser did not process. Larger images, and any that would not fit in what is left of PHP's `memory_limit`, are kept at their size and orientation; their metadata is still removed. 0 turns server decoding off. |

The page also shows what the browser you are using can do, and lists every
file and image field with what happens to its uploads.

The server budget counts 8 bytes per pixel: the decoded image and its turned
or scaled copy. With a `memory_limit` of 256M, that is about 28 megapixels.
The megapixel cap is what protects a server with no memory limit, or one
whose GD allocates outside PHP's accounting, as distribution packages do.

### Per field

Every image and file field's settings form has a *Client-side image
processing* section with three choices:

- **Use the site default.** Image fields follow the site defaults. File
  fields are not processed.
- **Use settings for this field.** The same settings as above, for this
  field only.
- **Never process uploads to this field.**

The field's own limits always win:

- A smaller *Maximum image resolution* set on the field is used instead of
  the module's.
- The field's *Minimum image resolution* is never undercut.
- Only formats the field accepts are written. An image field only accepts
  formats the server's image toolkit can read, so HEIC is never stored on
  an image field.

Choosing a format the field does not accept is refused with a message
saying which extension to add.


## Usage

Editors use upload fields as before. When they choose a file:

1. A line just above the field says *Preparing photo.heic…* while it is
   processed. Screen readers hear it through Drupal's live region.
2. The processed file goes into the field, and core uploads it as usual.
3. A summary stays above the field and is announced, for example:
   *photo.heic: converted from HEIC to JPEG, resized from 4032 × 3024 to
   2560 × 1920 pixels, location data removed (2.9 MB, now 612 KB).* It sits
   outside whatever the upload's AJAX response replaces (the field, the
   whole multiple-value field, or the Media Library form), so it survives
   the upload, and a multiple-value field keeps one summary, not one per
   item.

In CKEditor 5 the same processing runs between the editor receiving the
file and uploading it, so the editor's preview and the stored image are the
processed one. The summary is announced through the live region.

If a photo cannot be converted, such as a HEIC in a browser with no HEIC
decoder, an alert says why and what to do instead. The file is removed from
the selection rather than being sent to a server that would refuse it: the
server cannot read HEIC, so there is nothing for it to fall back to.

If a file is damaged so that its metadata cannot be found reliably, the
browser re-encodes it, which writes no metadata at all. When that fails
too, the summary says the location could not be removed in the browser, the
original goes up, and the server tries again (see the table below).

Processing one file can take at most two minutes. A step that stalls, such
as a hardware codec, never leaves the field busy or blocks saving the form:
the original is uploaded instead.

The upload help under each processed field says, for example, *Images
larger than 2560 × 2560 pixels are scaled down* and *Location and camera
data are removed from JPEG, PNG and WebP photos*. Core's own *will be
resized* line appears only on fields that set a maximum resolution of their
own.

### What is done when

Images are only re-encoded when there is a reason: resizing, turning a
sideways photo upright, or converting the format. When only metadata needs
removing, it is removed from the file's structure and the compressed picture
is copied byte for byte, so there is no loss of quality. The browser and the
server produce byte-identical results for this, which the tests check.

| Upload | In the browser | On the server, for unprocessed uploads |
|---|---|---|
| JPEG larger than the maximum | Scaled down, re-encoded at the quality setting | Scaled down by the module within the budget, in one pass with any turn, saved at the image toolkit's own JPEG quality (core's GD setting), not this module's |
| JPEG tagged as sideways (metadata removal on) | Turned upright, re-encoded | Turned upright within the budget. All eight orientations, mirrored ones with GD's flip; a toolkit that cannot mirror keeps the tag |
| JPEG, PNG or WebP with metadata | Removed without re-encoding. PNG and WebP keep their orientation as a minimal tag | The same, byte for byte |
| JPEG, PNG or WebP cut short after the header (a missing end marker, a lost tail) | Cleaned up to the damage, the rest kept as it is | The same, byte for byte |
| JPEG, PNG or WebP whose header cannot be walked | Re-encoded, which writes no metadata | Re-encoded within the budget, even when that makes it larger than the field's maximum file size: removing the location comes first. Otherwise stored as uploaded, with a warning to the editor, a log entry and a count on the status report |
| A field that keeps metadata, resized | Re-encoded; JPEG to JPEG keeps EXIF, XMP and IPTC with the orientation reset | The same for JPEG; PNG and WebP lose it, as with core's resize |
| HEIC or HEIF | Decoded where the browser can (Safari's own decoder; Chrome or Edge over HTTPS with the system's HEVC decoder) and saved as JPEG, WebP or AVIF. Elsewhere refused with a message, unless the field accepts HEIC, which then gets the original | No fallback: GD cannot read HEIC, so image fields refuse it. A file field that accepts HEIC (or `.jpg`, for a HEIC photo renamed `.jpg`) stores it as uploaded, with its metadata, and the editor is warned |
| AVIF with metadata | Re-encoded as AVIF where the browser can write AVIF | Stored with its metadata, and the editor is warned |
| An image with transparency, re-encoded to a format without it (JPEG or AVIF) | Saved in a format with transparency that the field accepts and the browser can write: WebP when AVIF was chosen, otherwise the source's own format, then WebP, then PNG. Drawn over white, never black, only when no such format can be used | Never converted to another format, so never flattened |
| Animated GIF, PNG or WebP | Never decoded. PNG and WebP lose their metadata without re-encoding | Never decoded or resized, so never flattened or refused. PNG and WebP lose their metadata without re-encoding |
| Animated AVIF (an image sequence) | Never decoded | Never decoded or resized, so never flattened |
| An image that would grow past the field's maximum file size when turned or resized; the toolkit saves at core's own JPEG quality | Kept at its size and orientation, its metadata removed without decoding, as on the server | Kept at its size and orientation, its metadata removed without decoding, the editor warned. The same within the user's disk quota, where custom code sets one |
| Static GIF larger than the maximum | Saved as PNG if the field accepts PNG | Scaled down within the budget |
| Over the server budget (40 megapixels, or what `memory_limit` allows) | Processed as usual, up to the browser's own limit | Not decoded: metadata removed without decoding, orientation kept as a tag, the editor warned |
| Over 100 megapixels (64 for HEIC) | Left for the server | As the row above |
| Not an image (PDF and so on) | Left as is | Unchanged |

A field's own *Maximum image resolution* keeps core's validator exactly as
core sets it. The module's pass runs first, so an image it has already
fitted is not re-encoded a second time.


## Browser support

Measured in Chromium 156 on Linux (the test suite) and Chrome for Testing
159 on macOS (by hand); the rest is from the browsers' documentation and
was not verified for this release. Every missing capability falls back to
the server path above, except HEIC conversion, which has no server path.

| Capability | Chrome and Edge | Firefox | Safari |
|---|---|---|---|
| Resize, rotate, remove metadata | Yes | Yes | Yes (15 and later) |
| Write WebP | Yes | Yes (96 and later) | No: writes JPEG instead |
| Write AVIF (HTTPS) | Yes, through WebCodecs' AV1 encoder (desktop) | Used when its WebCodecs (130 and later) offers AV1 encoding; not verified | No: writes JPEG instead, as it cannot write WebP either |
| Convert HEIC | Over HTTPS, where the operating system provides an HEVC decoder: macOS, and Windows with Microsoft's HEVC Video Extensions; not verified for this release. Not on Linux, and not in Chrome for Testing, which has no HEVC decoder (both measured: the photo is refused with a message) | No: refused with a message | With its own decoder, over HTTP too; expected from 17, which WebKit documents for images; not verified for this release |

The module checks each capability at run time rather than reading the
browser's name, so a browser that gains one starts using it with no update.


## Compatibility

- **Databases:** no tables of its own. The module stores its configuration
  and one State entry, `client_side_media.unremoved`: how many uploads were
  stored with metadata that could not be removed, and when the last was, for
  the status report. Uninstalling deletes it. It uses only the entity,
  config and State APIs. The test suite was run on Drupal 11.4 with SQLite
  and MariaDB, and on Drupal 12.0.0-beta2 with SQLite; the project's CI file
  adds PostgreSQL and SQLite jobs to drupal.org's default database job.
- **Hosts:** no paths, environment variables, CDN or external service. GD is
  enough. ImageMagick is not needed. Formats the server's image toolkit cannot
  read are never offered to image fields, and the status report says so.
  Writes happen only to the temporary upload being validated and, for the
  audit command, to stored files.
- **Themes:** the upload status uses core's markup and message classes and is
  placed by the upload's own AJAX wrapper, not by theme markup. Tested in
  Stark, Olivero, Claro and core's Default Admin theme. Gin was not available
  to test; it uses core's markup for these elements.
- **Languages:** every string is translatable. Sizes are formatted for the page
  language. The stylesheet uses logical properties, so right-to-left
  layouts mirror. Tested in Arabic.
- **Decoupled sites:** JSON:API, REST and CKEditor 5 file uploads get the
  same server-side treatment as the upload widget.
- **Optional modules:** Media Library, CKEditor 5, Field UI, Help, JSON:API,
  REST and Drush are each used when present and never required.
- **Server memory:** see the budget under Configuration. Measured on a
  48-megapixel sideways photo (8064 × 6048), the server path adds nothing to
  a PHP worker's resident memory with the defaults; the previous release
  added several hundred megabytes. The build report has the figures.


## Known limitations

- **No server fallback for HEIC.** PHP's GD cannot read HEIC, so a HEIC
  photo is converted only by a browser that can decode it: Safari, with its
  own decoder, and Chrome or Edge over HTTPS where the operating system
  provides an HEVC decoder. Any other browser (Firefox, Chrome on Linux, a
  Chrome build without an HEVC decoder) refuses the photo with a message that
  says what to do instead, such as using another browser or uploading a
  JPEG. A file field that accepts HEIC stores it unconverted.
- **HEIC conversion was not verified for this release** in Safari, or in
  Chrome or Edge with an HEVC decoder. The browsers tested (Chromium on
  Linux, Chrome for Testing on macOS) have no HEVC decoder, so the tests
  cover reading the container and the refusal, not a real decode.
- **HEIC, AVIF and GIF metadata is not removed on the server.** The server
  cleans JPEG, PNG and WebP. A HEIC stored on a file field that accepts it,
  an AVIF sent through an API, or a GIF with a comment keeps its metadata;
  for HEIC and AVIF with EXIF or XMP, the editor is warned and the log says
  so. In the browser, HEIC is converted and AVIF re-encoded, which removes
  it. The upload help names the formats it covers.
- **Other files keep their metadata.** TIFF and camera raw files (DNG and
  the like), SVG (which can embed a JPEG, EXIF included), PDF and video are
  stored as uploaded on a file field that accepts them.
- **Only uploads through the paths above are processed.** Files saved by
  code are not: `FileRepository::writeData()`, `file_save_upload()` behind a
  plain `#type => 'file'` element (core's theme logo and favicon uploads
  among them), migrations, and contrib uploaders that build their own
  `managed_file` element without calling `ManagedFileIntegration::apply()`.
  Nor is an image field's default image, uploaded on the field's settings
  form. Run `drush client-side-media:audit` to find and clean such files
  afterwards; it covers stored JPEG, PNG and WebP files whatever path they
  came by.
- **Kept metadata survives only JPEG to JPEG.** With metadata kept, a format
  change (HEIC to JPEG, JPEG to WebP, anything to AVIF) loses date taken and
  copyright. The field setting says so.
- **Wide-gamut color is converted to sRGB** when an image is re-encoded in
  the browser, since the canvas works in sRGB. On the server the ICC profile
  is carried across a turn or resize.
- **Mirrored orientations on ImageMagick** are kept as a tag, as only GD can
  mirror through Drupal's toolkit.
- **A CMYK or gray JPEG turned or resized on the server loses its color
  profile.** The toolkit writes RGB pixels, so only an RGB profile is carried
  across; another kind would describe the wrong channels.
- **Over the server budget, nothing is decoded.** Such an image is stored at
  its size, with its orientation tag, and the editor is told.

## Architecture

Server side (PHP):

- `SettingsResolver` combines the site defaults, a field's third-party
  settings and the field's own limits into a `ProcessingSettings` object.
- A `hook_field_widget_single_element_form_alter()` implementation covers
  every widget that produces a `managed_file` element. A form alter covers
  Media Library's upload form.
- `ApiUploadValidator` decorates core's `file.validator` service. On JSON:API
  and REST file upload routes and CKEditor 5's image upload route only, it
  adds the same validator the widget path gets, because core's upload
  controllers build theirs with no hook to add to them. For CKEditor it uses
  the editor's own `max_dimensions`.
- `ManagedFileIntegration::apply()` adds the `ClientSideMediaGuard`
  constraint, with cache tags for the settings and the field. It does not
  add core's `FileImageDimensions`, which decodes every image it sees; a
  one-sided maximum such as CKEditor's `1000x`, which makes core re-encode
  every image, is given a large other side. A `#process` callback,
  registered for every `managed_file` element, passes the settings to the
  browser as a `data-client-side-media` attribute.
- `ClientSideMediaGuard` runs on uploads to processed fields. It reads the
  pixel count with `getimagesize()` and decodes only within the budget,
  turning and scaling in one toolkit pass and carrying the ICC profile
  across. It removes metadata with `MetadataStripper`. It runs before
  `FileImageDimensions`, skips files that earlier validators refused, and
  never adds a violation.
- `MetadataStripper` walks JPEG segments, PNG chunks and WebP chunks. It
  drops metadata segments and bounds-checks every read. In JPEG it copies
  every segment that is not metadata; in PNG and WebP it copies only the
  chunks that make up or describe the picture (PNG's critical chunks and
  its color, transparency, density and animation chunks; WebP's bitstream,
  alpha, animation and ICC chunks), since a chunk it does not know, such as
  Content Credentials, can hold anything. A file cut short after its header
  is cleaned up to the damage; one whose header cannot be walked is
  refused, and the guard re-encodes it.

Browser side (`js/`, no build step):

- `csm.core.js` sniffs the format from the bytes (Windows reports HEIC files
  with an empty MIME type), reads dimensions and orientation, and removes
  metadata without re-encoding, using the same rules as the PHP class.
- `csm.heif.js` reads the HEIF container (ISO/IEC 23008-12), and only when
  the plan needs it: a HEIC to convert, or an AVIF the browser can do
  something with. Every count is checked against the bytes that would back
  it and against fixed limits, and all the work is charged to one budget.
  Item data is bounded by bytes as well: an item can never be larger than
  the bytes it is taken from, overlapping extents counting each time, and a
  file's items together can never be built into more than twice the file.
  Only the primary image's EXIF is read, up to 1 MB, and the HEVC grid is
  planned only where a decoder exists, within a pixel budget. So a crafted
  file costs a few milliseconds at most and is then uploaded as it is. It
  decodes HEIC in three ways, in order:
  1. The browser's own decoder, through `createImageBitmap` and then an
     image element (Safari).
  2. WebCodecs `ImageDecoder`.
  3. The HEVC tiles, handed to WebCodecs `VideoDecoder`, which uses the
     operating system's HEVC decoder. Grid tiles, `irot`, `imir` and `clap`
     are applied, drawn straight at the output size.

  No HEVC decoder is shipped, so there is no patent or license question.
  The decode order, and applying EXIF orientation only when there is no
  `irot` or `imir`, follow the design of Gutenberg's
  [`heic-parser.ts`](https://github.com/WordPress/gutenberg/blob/trunk/packages/upload-media/src/heic-parser.ts),
  the reference this reader was written against; the code is this module's
  own.

  The reader runs on the page's main thread rather than in a Worker. Its
  work budget already bounds it to a few milliseconds on any input (the
  test suite fuzzes it), and a Worker would add a second script URL that
  JavaScript aggregation, CDNs and a `worker-src` Content Security Policy
  can each break.
- `csm.avif.js` writes AVIF. No browser's canvas can (asking for `image/avif`
  quietly returns a PNG). Instead the image is encoded as one AV1 key frame
  with WebCodecs' `VideoEncoder`, and wrapped in the container the AV1 Image
  File Format specification describes. Quality maps to the AV1 quantizer as
  libavif maps it.
- `csm.pipeline.js` checks capabilities and decides, per file, whether to
  pass it, clean it or re-encode it. It then decodes with
  `createImageBitmap`, scaling while decoding where the browser allows. It
  steps down by halves for quality, and encodes with the canvas or the AV1
  encoder.
- `client_side_media.js` listens for `change` on the document in the
  capturing phase. It sees an upload field's change event before core's
  `file.js`, holds it back while processing, puts the processed files into
  the input with `DataTransfer`, and fires the event again. Core's own
  extension check and automatic upload then run unchanged.
- `editor.js` connects every CKEditor 5 instance. It wraps the editor's
  `FileRepository` upload adapter factory so each file is processed between
  the editor receiving it and the adapter sending it. It checks the shape of
  CKEditor's loader first, so if that ever changes, images simply go up
  unprocessed and the server does the work.

Processing runs one file at a time, so several large photos never sit in
memory together.


## Libraries and licensing

drupal.org does not allow third-party code in project repositories, and its
Licensing Working Group does not allowlist LGPL-3.0 or Apache-2.0 libraries.
The usual way to do this work in a browser would need such libraries:
WordPress 7.1 uses wasm-vips, which bundles LGPL-3.0 libvips, libheif and
glib, and libheif's HEVC decoder libde265 is LGPL-3.0 too.

This module uses none of them. Everything is either the browser's own API
(`createImageBitmap`, canvas, `OffscreenCanvas`, WebCodecs `VideoEncoder`,
`VideoDecoder` and `ImageDecoder`) or code written for this module and
licensed GPL-2.0-or-later like the rest of it. That includes the HEIF
reader, the AVIF writer and the metadata strippers.

So there is nothing to download, nothing for composer or asset-packagist to
fetch, and nothing in `/libraries`. The cost is that HEIC and AVIF depend on
the codecs the browser and operating system provide; the browser support
table above shows where that falls short. A future optional submodule could
use a WebAssembly codec for the remaining cases, installed by the site into
`/libraries`, if its license allows it there.


## API

### Use it on your own upload element

```php
use Drupal\client_side_media\Element\ManagedFileIntegration;
use Drupal\client_side_media\SettingsResolver;

$settings = \Drupal::service(SettingsResolver::class)->build([
  'max_width' => 1600,
  'max_height' => 1600,
  'format' => 'webp',
  'quality' => 80,
  'strip_metadata' => TRUE,
], ['jpg', 'jpeg', 'png', 'webp']);
ManagedFileIntegration::apply($form['photo'], $settings);
```

Call `apply()` where the element is defined, not in a `#process` callback.
Form API saves an upload before `#process` callbacks run, and the
server-side validators must be in place by then.

### Change the settings for a field

`hook_client_side_media_settings_alter()` receives the resolved values and
the field definition. See `client_side_media.api.php`.

### React in the browser

The file input fires `client-side-media:processed` before handing the
files to core. `event.detail.results` holds, for each file:

- `file`, `changed` and `actions` (`resize`, `convert`, `rotate`, `strip`,
  `location`).
- `before` and `after` (format, width, height, size).
- `reason`, when the file was passed through.
- `metadataKept`, when metadata that should have gone could not be removed
  in the browser (a damaged file); the server tries again.
- `ms`, the time taken.

`Drupal.clientSideMedia.processFile(file, settings)` processes a `File`
from your own scripts; `processWithDeadline()` does the same within the
overall deadline, falling back to the original.

### Services and commands

- `Drupal\client_side_media\SettingsResolver`
- `Drupal\client_side_media\Metadata\MetadataStripper`
- `Drupal\client_side_media\MetadataAudit`
- `drush client-side-media:fields` (`csm-fields`) lists every file and image
  field and what happens to its uploads.
- `drush client-side-media:audit` (`csm-audit`) counts stored JPEG, PNG and
  WebP files that still carry GPS or other metadata, and says what would
  happen to each (`--list`).
  - Each file follows its fields: it is cleaned only when every field using
    it removes metadata (or, for images in text, when CKEditor uploads are
    processed). Files used by a field that keeps metadata or is not
    processed, used where the field cannot be told, or not used at all, are
    left alone. `--ignore-field-settings` cleans them anyway.
  - `--strip` alone is a dry run. `--strip --no-dry-run` writes, after a
    confirmation that says how many files change.
  - Originals are copied first to `--backup-dir`, by default
    `private://client_side_media/backups/<date>`, with a `manifest.csv`.
    The backup directory must be private files or a directory on the server
    outside the web root: `public://`, `temporary://` and remote schemes
    are refused, since the copies keep everything being removed, GPS
    included. Without private files there is no default: give `--backup-dir`
    with a directory outside the web root, or `--no-backup`.
  - **Delete the backups once you have checked the cleaned files.** The
    command says where they are after each write; nothing deletes them for
    you.
  - Files are written through Drupal's file system service, with the site's
    permissions, and checked to still decode. Image style derivatives of
    each changed file are flushed.
  - `--location-only` removes only coordinates and keeps the rest:
    - EXIF: the GPS directory is zeroed in place; the camera, date, creator
      and rights stay.
    - XMP: every property whose name speaks of GPS, latitude, longitude or
      altitude, in any namespace and any case, with a prefix or without
      (whatever characters the prefix is written in), is blanked out:
      `exif:GPS*`, DJI's `drone-dji:GpsLatitude`, `GpsLongitude`
      (and the misspelt `GpsLongtitude`), `AbsoluteAltitude` and
      `RelativeAltitude`, `Camera:GPS*`, bare `geo:lat`/`geo:long`, a
      prefix-less `<GPSLatitude xmlns="…">`, and IPTC's `LocationCreated` and
      `LocationShown`. The packet keeps its size, and creator, rights,
      captions and every other property stay.
    - **Textual places stay:** `photoshop:City`, `State` and `Country`,
      `Iptc4xmpCore:Location` and `CountryCode`. Remove them with a full
      `--strip` if they matter.
    - **The safety net, for coordinates under other names.** After that, a
      packet in which any value is still a coordinate is dropped whole. A
      value is an attribute value, an element's text or a list item, trimmed
      of whitespace (any amount, line breaks and no-break spaces included)
      and of a CDATA wrapper, with character references read (`&#xA;`,
      `&#xB0;`, `&quot;`). It counts only when the whole value is exactly one
      coordinate in one of these notations, and nothing else:
      - a pair of decimal degrees, 3 to 20 decimals each, separated by a
        comma or semicolon or by whitespace alone: `45.523,-122.677`,
        `45.5231 -122.6765` (GeoRSS),
        `45.523100000000005,-122.67650000000001` (as software prints floats);
      - with a sign, or a degree sign, `deg` or `degrees`, or a hemisphere
        letter after each number: `45.5231N, 122.6765W`,
        `45.5231°, -122.6765°`, `45.5231 deg, -122.6765 deg`;
      - with decimal commas when the separator is a semicolon:
        `45,5231; -122,6765`;
      - any of the above followed by an altitude: `45.5231,-122.6765,120.5`;
      - XMP's own GPS form, alone or as a pair: `45,31.3860N`, `45,31,23N`;
      - WKT: `POINT(-122.6765 45.5231)`, `POINT Z (… … height)`;
      - a pair in brackets: `[45.5231, -122.6765]`, `(45.5231; -122.6765)`;
      - a JSON object of exactly a latitude (`lat`, `latitude`), a longitude
        (`lng`, `lon`, `long`, `longitude`) and optionally an altitude (`alt`,
        `altitude`, `elevation`, `ele`, `height`), in any order:
        `{"lat":45.5231,"lng":-122.6765}`.

      The numbers must be plausible degrees: both at most 180 and one at
      most 90 (in JSON, the latitude at most 90).
    - **One namespace is exempt from the safety net:** Camera Raw's
      (`http://ns.adobe.com/camera-raw-settings/1.0/`, usually `crs:`), whose
      develop settings hold pairs of decimals such as `crs:ReferencePoint`.
      It is recognized by its URI, under whatever prefix a packet binds to
      it anywhere in the packet. Its values are skipped: an attribute's,
      and an element's text or list items, up to 8 KB inside the element.
      A packet with more than 64 such values is dropped. A location *name*
      still counts in it, as in every namespace.
    - **Out of scope under other names:** prose, and every other notation.
      Examples include a pair inside longer text (`seen at 45.523,-122.677
      today`), a JSON object with any other key, a rectangle or list of more
      numbers (Windows face regions, MWG areas), and numbers with more than
      20 decimals. Version numbers, dates, document IDs and Lightroom brush
      dabs (`d 0.395604 0.488372`) are not taken for coordinates either.
    - Extended XMP segments, UTF-16 packets, compressed PNG XMP, packets over
      1 MB and packets that name a location word more than 1,024 times are
      not edited either: they are dropped.
    - **It targets structured location data, not prose.** Location names in
      any namespace, and the notations listed above under other names: a
      caption that gives a place in words or numbers (*"lat 45.52 lon
      -122.67"*) is free text and stays. Only a full `--strip`, which removes
      the whole packet, is guaranteed to leave no location behind.
    - Multi-picture extras, which carry GPS of their own, are dropped.
      Comments and IPTC stay.
    - Coordinates are looked for wherever readers find them, not only in
      the EXIF block and the XMP packet: Photoshop's image resources in
      JPEG's APP13 (which hold EXIF and XMP besides IPTC), XMP behind an
      older or vendor header in any other APPn segment, Content Credentials,
      XMP in a PNG tEXt or zTXt chunk, and EXIF whose first directory runs
      past its end (which counts as a location, since readers still take
      what they can from it). Such a block that records a location cannot be
      edited in place, so it is dropped whole, with any IPTC in the same
      APP13.
    - PNG text chunks holding EXIF or XMP as ImageMagick writes them (a
      "Raw profile type exif", "xmp" or Photoshop's "8bim", hex-encoded and
      often compressed) cannot be edited in place, so they are dropped and
      count as a location. Content Credentials (C2PA, in JPEG's APP11) and
      other PNG and WebP chunks the module does not know are dropped too.
  - It works in batches of file IDs (`--batch-size`), and `--limit` stops
    early. Remote stream wrappers are skipped.


## Troubleshooting

**Nothing seems to happen in the browser.** Open the settings page: the
*This browser* panel lists what the current browser can do. A browser
without support logs one line to the console
(`Client-Side Media: ...; uploads are processed on the server.`) and
uploads normally.

**HEIC photos are refused.** The browser could not decode the photo, and
the server cannot read HEIC, so there is no fallback. Safari reads HEIC with
its own decoder, over HTTP too. Chrome and Edge need HTTPS (over HTTP,
browsers hide the codecs this uses) and an HEVC decoder from the operating
system: macOS has one, Windows needs Microsoft's HEVC Video Extensions, and
Linux has none. Firefox cannot read HEIC. The message names the limitation
it found; otherwise use another browser, or upload a JPEG.

**AVIF is chosen but files arrive as WebP or JPEG.** The browser cannot
write AVIF: it has no AV1 encoder (Safari), or the site is on HTTP. The next
format the field accepts is used instead: WebP, or JPEG where the browser
cannot write WebP either, as in Safari. The status report warns about HTTP.
Image fields also need a toolkit that reads AVIF: GD built with AVIF
support.

**Sideways photos in image styles.** Core's image toolkit ignores EXIF
orientation. With *Remove location and other metadata* on, both paths turn
photos upright, the server within its budget. With it off, the module keeps
the original file, metadata included, unless it has to resize it, which
turns it upright too.

**"The image is too large for the server to turn upright or resize".** The
upload was not processed in the browser and is over the server budget. Raise
*Largest image the server turns upright or resizes*, or PHP's
`memory_limit`, if the server can afford it.

**The status report counts damaged uploads.** Each was damaged so that its
metadata could not be found and the image toolkit could not re-encode it
either, so it was stored as uploaded. The editor was warned at the time and
the log has an entry for each.

**The status report warns about HTTP.** It checks the request you viewed it
with. Behind a proxy that terminates TLS, set `reverse_proxy` in
settings.php so Drupal knows the original request was HTTPS.


## FAQ

**Does this replace server-side validation?** No. Every check core does still
runs. The browser's work is an optimization. For uploads to processed
fields, Media Library, CKEditor 5 and the JSON:API and REST upload routes,
whoever sent them, the server repeats the metadata removal for JPEG, PNG
and WebP, and the size limit within its memory budget.

**Does it keep the original file?** No. Unlike WordPress, which keeps the
original next to a scaled copy, the processed image is what is stored. Set a
field to *Never process* if you need originals.

**Why not generate image styles in the browser, as WordPress does?** Drupal
builds image style derivatives on the server, on demand, from the stored
original, and core's image styles can already convert derivatives to WebP
and AVIF. What the server cannot do well is decode a huge or HEIC original,
and that is what this module takes care of.

**Is color preserved?** The browser's canvas works in sRGB. Wide-gamut
photos are converted to sRGB when they are re-encoded in the browser. The
original's color profile is kept when they are only cleaned, and carried
across when the server turns or resizes a JPEG.

**What about animated GIFs, PNGs and WebPs?** They are never decoded, in
the browser or on the server, so they keep every frame. PNG and WebP lose
their metadata without re-encoding.


## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
