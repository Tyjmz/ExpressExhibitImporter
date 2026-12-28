# Changelog

## 0.0.9.8 (candidate)

- Preserve validated PDF iframe filename titles as candidate hints, require an unambiguous exact Classic original URL for those hints, and apply the existing request budget during the entire fallback scan. Add parser-to-preflight regressions based on the reported Prevention and Tolowa source evidence; live source and Omeka runtime verification remain outstanding.
- Narrow hash-named signed CDN PDF attachments using the exact mapped Classic Files API record's archival filename before applying the existing local candidate cap. Verify PDF-backed Mapping markers as owned local documents with Classic MIME, size, MD5, and local SHA-256, retaining text-only map popups and linking the verified local original from the ordered location list. Remove source audio elements and their CDN fallback links from planned HTML so native audio blocks use only the selected local media.
- Resolve signed CloudFront MP3 attachments through exact Classic file URL/MIME/size/ownership checks while retaining HTTPS and source-API provenance safeguards. Narrow filename-backed PDF checksum fallback candidates by exact validated Classic file URL identity before retaining the existing candidate limit and checksum verification. Add an explicit batch exclusion choice for genuinely empty source pages, distinct from separate title-only approval.
- Version 0.0.9.8 adds encoded PdfEmbed exact-file resolution, leaf-level sibling and nested-caption association, native MP3 attachment support, checksum verification for renamed mismatched image filenames, and the existing explicit administrator approval gate for structurally empty source pages. Synthetic offline fixtures cover the Northwestern California evidence patterns; live Omeka runtime verification remains outstanding.
- Preserve allowlisted YouTube playback and playlist parameters in administrator diagnostics while continuing to omit arbitrary query strings and credentials. Regression tests separate preflight diagnostics, planned captions, and Omeka purifier behavior; Omeka integration verification requires the pinned local Omeka and HTML Purifier sources.

## 0.0.9.7 (release candidate)

- Consolidate the tested PDF attachment, native Mapping-compatible map, provenance/checksum, archival filename, equivalent-media selection, caption, ordering, and security improvements on top of main.
- Runtime evidence for the HSU Rare Books exhibition: the original preflight passed 5/10 pages; an external Omeka2Importer patch recovered 82/82 media records; the importer preflight then passed 8/10 pages. Following PR #23's filename and equivalent-media selection fixes, all 10 pages were created in the local Omeka testing center (IDs 144–153), with images, galleries, captions, and narratives confirmed by visual inspection.
- Attachment-by-attachment media fidelity and accessibility verification remain outstanding. The runtime evidence applies to this exhibition only; this release candidate is experimental and is not production-ready.

- Accept archival Unicode and punctuation-rich image filenames, including colons, as literal comparison metadata. Reject path separators and control characters without parsing a filename as a URL; keep PNG original MIME, size, Classic MD5, local SHA-256, source mapping, ownership, visibility, and read-budget verification independent of JPEG thumbnail derivatives. The previous image filename check excluded `:` and therefore rejected names such as `Robe à la Française Date: ca. 1770...png`.
- When multiple local media records match one verified Classic image, expose an equivalent-media choice only after the Classic file identity, unique source-specific parent mapping and reverse ownership, MIME, size, MD5, local SHA-256, visibility, metadata, and accessible alt text/language all verify. Require an explicit media selection and administrator confirmation, identify each candidate in preflight, bind the selection and evidence into the fingerprint, and repeat verification before creation. Conflicting or over-budget candidates remain blocked; archival records are never changed. Synthetic tests only; Omeka Test Center verification remains outstanding.
- Accept the Classic JPEG filename extension `.jpe` alongside `.jpg` and `.jpeg` during checksum-backed image resolution. Keep thumbnail derivatives separate from original filename and URL identity, retain existing MIME, mapping, ownership, checksum, visibility and resource-budget checks, and use image-specific diagnostics for ordinary exhibit attachments.
- Narrow both filename-backed PDF checksum fallbacks to source-endpoint-mapped PDF media with unique reverse item ownership before candidate verification. Prioritize validated URL/object filename matches before enforcing the existing eight-candidate cap; preserve exact embedded URL identity, checksum checks, and cumulative request/read/time limits.
- Integrate PDF-object and native Mapping compatibility and verify filename-backed map and gallery images using their item-owned Classic file metadata, legacy MD5, and local SHA-256. Reuse bounded checksum reads and per-plan verification without discovering candidate parents. Synthetic tests only; Windows Omeka Test Center verification remains outstanding.
- Support the explicit Classic `layout-file` structure using existing image/PDF attachment extraction and native Omeka S media blocks; preserve mixed-media source order and caption associations. Classify JPEG derivatives backed by verified PDF Classic MIME/original metadata as native PDF media, while missing local PDFs remain blocked.
- Distinguish external narrative images from linked Classic item attachments. Replace external images in place with accessible, explicit no-download disclosures, preserve surrounding text/captions/order, and block same-source archival-looking images without verified item associations. No external fetch domains or download behavior were added.
- Ignore semantically empty attachment-caption containers, including blank, whitespace-only, and nonbreaking-space paragraphs, while continuing to block multiple substantive or otherwise ambiguous captions.
- Extract supported landing narratives with formatting and credits while excluding common site chrome and child-page navigation; disclose external images and improve the diagnostic for exhibitions that appear structurally empty without increasing the 12-page batch limit.
- Preserve checksum-assisted image verification and native Mapping compatibility from the integration baseline. Equivalent duplicate media records remain ambiguous and blocked unless all archival identity and ownership checks prove safe interchangeability; missing archival media remains outside scope.
- Added sanitized synthetic regression coverage. Omeka S runtime and Mapping integration verification remain outstanding.
- Stop source operations on HTTP 429, report Retry-After and retry guidance, enforce future retry times in the current administrator session, and pace source requests without long sleeps. Reuse successful page responses within an operation while retaining fresh creation-stage revalidation and fingerprint checks. Synthetic tests only; Omeka runtime verification remains outstanding.
- Distinguish newly blocked batch revalidation from a changed fingerprint, show current page errors, and continue to block creation in both cases.
- Stabilize the batch fingerprint when signing parameters rotate on unsupported HTTPS iframe sources without changing embed validation, administrator review, or fingerprinting of persisted links and content.
- Fix preview and batch caption diagnostics to omit URL queries while retaining the original planned captions.
- Synthetic controller and rendering regressions cover these cases; institutional and Omeka S runtime verification remain outstanding.

## 0.0.9.6 (experimental)

- Fix the caption test fixture transformation to preserve its standalone footnote destination with either LF or CRLF line endings; production purification and footnote handling are unchanged.
- Do not require image/media resolution for text-bearing `layout-file-text` or `layout-gallery` blocks whose attachment containers are empty. Omit completely empty blocks with explicit block-specific diagnostics; pages without substantive content remain blocked unless the separately approved empty-source exception applies.
- Distinguish a structurally empty `exhibit-blocks` source container from unsupported content or extraction loss. Permit a title-only page only with separate required administrator approval, in both single-page and batch creation; otherwise empty pages remain blocked.
- Add block-specific preflight failures that report the source block number, layout classes, detected attachment types, and reason while retaining media-resolution status and candidate IDs.
- Omit URL query strings from administrator preview diagnostics while preserving source links in the planned page content.
- Convert the observed `layout-geolocation-map` literal JSON schema into a reviewed accessible location list without executing source JavaScript. Validate numeric coordinate bounds, unique same-source item references, exact source-specific Classic Importer mappings, and returned local item IDs; reject malformed or ambiguous map structures. Omit scripts, tiles, marker icons, and signed thumbnails, and require explicit administrator review.
- Add regression coverage for text-only and empty attachment containers, omitted empty blocks, empty-page rejection, gallery thumbnail extraction/order, malformed and ambiguous map data, mapping validation, ordered repeated coordinates, fallback content, and unsupported-layout diagnostics.
- Fix empty-source detection for real Exhibit Builder pages: the empty `exhibit-blocks` container no longer falls back to a synthetic candidate block when the surrounding page only has standard chrome (nav, header/footer, page navigation, the page-title heading, inert scripts). Other text, media, headings, lists, or interactive scripts outside the container still block, and title-only creation still needs separate approval. Regression covers extraction-to-plan and batch preflight.
- Omeka S Test Center verification remains outstanding. Source DOM evidence confirmed the Design in Research Bibliography page is structurally empty; actual page imports, real media mappings and ownership, and the approved title-only page rendering still require runtime verification.

## 0.0.9.5 (experimental)

- Resolve approved PdfEmbed viewers with historical PDF URLs in their titles using an exact local source and source-specific item mapping, only when one owned Classic file confirms both the historical `original_filename` and current viewer `file_urls.original` identities. Reject contradictory or ambiguous matches without fetching PDF URLs.
- Normalize protocol-relative and safe relative direct PDF iframe sources against the HTTPS source page, and safely handle browser-decoded HTML entities. Ignore temporary signing query values and allow only standard page/zoom fragments for identity matching; explicit ports, unsafe fragments, traversal paths, credentials, malformed encoding, and double-encoded PdfEmbed file values remain rejected. Preflight now reports the failed PDF recognition stage without echoing URL credentials, and blocks mixed-media pages when a PDF candidate cannot be classified.
- Recognize Omeka Classic PdfEmbed PDF.js viewer URLs only on the source host and approved paths. Decode and validate the underlying HTTPS PDF URL, discard query parameters from persisted document URLs, and resolve it only through the mapped Classic item, owned local media, exact file metadata/source matching, and verified PDF MIME types. Attach PDFs using native Omeka S media blocks; never migrate the obsolete viewer or link to potentially expiring document URLs. Missing, ambiguous, or unverified PDF matches block import.
- Recognize direct HTTPS PDF embeds and PdfEmbed viewers whose file URL has no explicit item link. Match the normalized full source URL to existing local PDF media, verify the local parent item's Classic Importer mapping for the selected source endpoint, then require a unique owned remote Files API record with an exact full-URL `original_filename` or `file_urls.original` match and PDF MIME type. Filename-only matches, unmatched endpoints, and ambiguous or unverifiable candidates are blocked.
- Extend provider-specific iframe validation to HTTPS `archive.org/embed/IDENTIFIER`. Preserve video order, captions, attribution, and narrative in accessible external-link fallbacks. Require explicit administrator review and continue to prohibit iframe rendering.
- Associate captions with image, PDF, and external video occurrences; accept file-text blocks containing validated PDFs or supported external videos without images. Show media type and exact/unresolved media matching diagnostics in preflight.
- Add synthetic PDF/video fixtures and tests for provider/path validation, encoded file parameters, signed URL removal, MIME and ownership checks, exact/ambiguous/missing matches, caption association, ordering, video-only blocks, and regression protections.
- Show the resolved remote item, mapped local item, selected media ID, and exact matching method during single-page and batch preflight.
- Increment the administrative version label and source request user agent to 0.0.9.5.
- Omeka S Test Center verification remains outstanding for native PDF media rendering, real Classic Importer mappings and MIME values, Internet Archive link behavior, captions, page creation, and navigation.

## 0.0.9.4 (experimental)

- Preserve reference text when Omeka strips internal footnote anchors, replacing fragment links with clearly labeled original-page links after validating both the source targets and the configured purifier's output. Missing, unsafe, duplicate, colliding, or unpreservable references block import; empty destinations without adjacent reference text block the fallback. Safe page-specific IDs and local links remain in use when the existing purifier permits them.
- Do not configure Omeka's cached, shared purifier or enable IDs globally. Source narrative remains separate from captions even when their content matches.
- Detect external iframes in page extraction and preflight; validate TimelineJS against its exact HTTPS host, approved embed path, and allowlisted configuration parameters. Reject unsupported providers, paths, query keys, unsafe URLs, and temporary signing credentials without fetching embed URLs server-side.
- Preserve validated TimelineJS configuration in a descriptive, accessible external link fallback. Since the current Omeka S page-block path has no secure provider-aware embed mechanism, no iframe is emitted and HTML Purifier remains unchanged. Require separate administrator approval for external embeds.
- Surface unsupported embed loss, prevent title-only pages when unsupported removal leaves no substantive content, and add synthetic fixtures for valid, unsupported, standalone, and empty-page cases.
- Integrate the existing 0.0.9.2 exact-media and 0.0.9.3 caption/rich-content implementations and tests. Automated coverage is added; Omeka S 4.1.1 runtime verification remains outstanding.

## 0.0.9.3 (experimental)

- Fixed caption association for multiple image anchors with sibling slide metadata, preserving attachment order, repeated item occurrences, missing captions, and existing gallery behavior while blocking ambiguous captions.
- Preserve sanitized rich caption and narrative HTML, including paragraphs, attribution, lists, emphasis, safe links, and local footnote fragments. Unsupported or unsafe markup is reported; captions are excluded from narrative output.
- Namespace referenced fragment IDs and check actual Omeka HTML purification during preflight. Footnotes are blocked if links or destinations would be removed; the default Omeka S HTML Purifier disables IDs when enabled, and must be configured by an administrator to preserve them. No site-wide security settings are changed.
- Added synthetic regression tests. Omeka S 4.1.1 Test Center verification of page creation, rendering, footnotes, media resolution, and navigation remains outstanding.

## 0.0.9.2 (experimental)

- Added exact multi-media resolution using the public Classic Files API: exhibition derivatives are matched against file URL metadata with signed query strings ignored, then the original filename/URL is compared with local media source URLs. Remote file parent ownership and local item/media ownership are verified.
- Added bounded, per-operation file metadata caching and pagination through the existing DNS-pinned, SSRF-protected transport. API requests are restricted to the validated source host and `/api/files`; returned media URLs are never fetched. API credentials are not used.
- Preserved single-media fallback when metadata is unavailable or does not match, while blocking contradictory, missing, and ambiguous resolutions. Preflight reports the selected media/method or unresolved candidates with local administrative links; attachment order, captions, narrative text, and layout data remain unchanged.
- Added automated synthetic coverage for media matching, pagination, failures, ownership, single-file fallback, captions, ordering, layouts, and redirect/navigation regressions. Automated checks are distinct from the pending Omeka Test Center runtime verification.

## 0.0.9.1 (experimental)

- Added bounded, manually validated same-host HTTPS redirects with public IPv4 checks on every hop, loop detection, and path restrictions. Source credentials and cookies are not forwarded.
- Preserved exhibition identity when a root redirects to a content page, importing that page once as content and using it as the navigation root instead of inventing a landing page. Other candidate page redirects block batch creation for manual review.
- Redirect handling has automated coverage but awaits runtime verification in Omeka Test Center. Existing compatibility, regression, security, and accessibility limitations remain.

## 0.0.9 (experimental)

- Improved exhibition-directory discovery for the source browse route with bounded pagination scanning, relative and absolute same-host link handling, duplicate removal, source-reported count extraction, and incomplete-discovery/network warnings. Discovery remains bounded, preserves document order, and does not follow redirects or bypass source visibility restrictions.
- Added sanitized HTML fixture coverage for single-page and paginated directories, relative and absolute links, duplicates, invalid links, source count reporting, and network/error handling. Automated validation is distinct from Omeka S runtime testing.
- Runtime verification confirmed that the test source contained 19 exhibitions: 17 publicly available and two private. The module discovered all 17 public exhibitions and accurately reported the unauthenticated source count. Independent cURL checks confirmed the directory count and HTTP 404 responses for the private exhibitions; the project lead subsequently verified their private status in the source administrative dashboard. No discovery bug was demonstrated. The module respects source visibility restrictions and currently supports publicly accessible exhibitions only.
- Broader pagination, compatibility, regression, security, and accessibility testing remain outstanding.

## 0.0.8 (experimental)

- Added preview and confirmed application of nested navigation for existing batch-imported pages on private sites, with conflict checks. Homepage behavior remains unverified.
- Organized the module metadata, configuration, controller, and view into their Omeka S module directories.
- Runtime testing on Omeka S 4.1.1 in a Windows XAMPP development environment migrated the Books: Rare and Local exhibition from Researching the Redwoods to a private destination test site. The test created five native pages, resolved eleven existing media attachments, and prepared eighteen native content blocks. It preserved narratives, captions, and curator attribution, and reconstructed native grid layouts and multi-image galleries.
- Runtime testing verified duplicate page prevention, recognition of an existing exhibition navigation hierarchy, reconstruction of nested exhibition navigation, preservation of the existing Browse navigation link, and frontend navigation rendering and functionality. These results apply to the tested exhibition and do not establish compatibility with other imports.
- Known limitations: image orientation issues were observed in the local thumbnail-generation environment; alternative text requires human review; and automatic rollback is not yet implemented. Broader compatibility, security, and accessibility testing remain necessary.

## Earlier development milestones

The repository's earlier documentation records these implemented milestones; their version headings do not establish that each feature passed runtime testing.

- 0.0.2-0.0.4: Exhibition and page discovery, content previews, original-item mapping, and caption and layout detection.
- 0.0.6: Experimental private-site page creation using native grid layouts and existing media.
- 0.0.7.1: Private-site batch creation with preflight checks and duplicate-slug prevention.
- 0.0.7.2: Allow missing captions while blocking ambiguous captions and missing item mappings.
