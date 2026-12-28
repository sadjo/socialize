# Changelog

All notable changes to Socialize are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.9.109] - 2026-12-28

### Security

- Dependencies: league/commonmark updated to 2.12.0 and spomky-labs/pki-framework to 1.7.0, fixing the advisories
  reported by `composer audit` (unlimited fetching in the Embed extension, name constraint cost)

### Fixed

- CI: the test schema migrations run with 512 MB, like the container entrypoint

## [0.9.108] - 2026-12-28

### Added

- Facebook import: the JSON export of Facebook (*Download your information*) is imported like an Instagram archive
  (posts with photos or videos, carousels, stories, original dates, EXIF without the upload IP). The archive type is
  detected automatically; `app:import:archive` is the new name of the import command (`app:import:instagram` remains)
- Cross-post detection: a post that seems to already be on the account (repost between Instagram and Facebook, or sent
  from Socialize) is set to *Don't import*, with a link to the existing post; the choice stays editable
- Same-day merge: at step 3 of an import, the posts of a same day can become a single carousel, with the captions of
  your choice (joined, separated by a blank line, then editable); *Merge all* handles every day at once. Published
  posts: *⋯ › Merge with same-day posts*, offered only when nothing would be lost (same visibility and state, no likes
  or comments, never sent to Instagram)

### Fixed

- Instagram settings: a Meta app secret saved with another `APP_SECRET` no longer causes an error 500; the page asks
  for it again
- Import: launching an import with thousands of posts no longer comes back to step 3 (PHP `max_input_vars` limit)
- Fresh installs: the full migration chain no longer exceeds PHP's default memory limit

## [0.9.107] - 2026-12-22

### Security

- Dependencies: Twig updated to 3.32.1 and league/commonmark to 2.11.1, fixing the advisories reported by
  `composer audit` (autoescape strategy of embed blocks, Markdown memory exhaustion)

## [0.9.106] - 2026-12-22

### Added

- Pinned posts: *⋯ › Pin to profile* puts up to three of your posts at the top of your profile grid (or of the Texts
  tab), marked with a pushpin, the last one pinned first. Pinning keeps the post's visibility; archiving unpins it
- Public profile theme: *Settings › Appearance › Your public profile theme* chooses the theme signed-out visitors see
  on your profile (light, dark, night violet, or automatic to follow their device); signed-in people keep their own

### Fixed

- Public profile: the “Powered by” footer is centred and stays at the bottom of the window, with room above it

## [0.9.105] - 2026-12-18

### Added

- Languages: the whole interface is available in English and French. It follows the browser's language, or the
  choice made with the EN / FR switch at the bottom of the menu, on the sign-in screen or in *Settings › Appearance*,
  saved on the account (Mastodon sign-ins included) and in a cookie for visitors. E-mails and notifications are sent
  in the recipient's language; dates, the built-in guide and number formats follow the language.
  `APP_DEFAULT_LOCALE` sets the instance language (English by default)

### Changed

- Page addresses are in English (`/compose`, `/settings`, `/stories/new`, `/slideshows`, `/login`…); the former
  French addresses permanently redirect to them, so links already shared keep working. Federation addresses and
  OAuth callbacks are unchanged

### Documentation

- Screenshots and demo video in English; the English user guide and wiki pages name the English interface labels
  (README, website, docs)

## [0.9.104] - 2026-12-17

### Fixed

- Website: the GitHub button of the top bar has the same height as the language and theme buttons, with the GitHub
  logo (website)

## [0.9.103] - 2026-12-17

### Documentation

- New screenshots and demo video: decorated stories, the full-screen story editor (text, stickers, filters),
  slideshows playing for the TV and the slideshows screen, text post with link preview; shown in the README and on
  the website (README, website)

## [0.9.102] - 2026-12-17

### Documentation

- README and website: features brought up to date — story editor (styled texts, stickers, free GIFs, filters,
  stories shared to Instagram as you see them), slideshows for the TV, share by link, text posts with link preview,
  pinch to zoom, several accounts signed in at once, install page and built-in guide (README, website)
- Wiki: home pages, dedicated `media` worker (videos, story rendering, slideshow videos), `app:media:detect-audio`
  command, FAQ on shared stories without texts or music and on slideshow videos (wiki)

## [0.9.101] - 2026-12-17

### Added

- Stories: a story editor shows each chosen photo or video in portrait format; add several texts per story, with a
  choice of six free fonts, four backgrounds (none, solid, translucent, outline), alignment and colour; drag a text to
  place it, pinch it to resize or rotate it, drop it on the bin to remove it. The viewer shows the texts at the same
  place on every screen, the story fitting entirely on screen
- Stories: sharing to Instagram (share sheet or automatic posting) sends the story as you see it, texts burnt in and
  music mixed into the sound; a photo with music becomes a 15-second video, a video is cut at 60 seconds. With music,
  a video story's own sound can be muted, kept in the background or at full volume
- Stories: stickers (emojis, mention linking to the profile, hashtag, place, time, and free images and animated GIFs
  from OpenMoji and Openverse, searched and relayed by the server, copied when publishing, credited in the viewer)
  and eight colour filters, chosen from a preview strip or by swiping the story; both are burnt into the shared file
- Stories: the editor opens full screen, as on Instagram: tools over the story (text, stickers, music, filters), text
  typed directly on the story with colours and fonts above the keyboard and a vertical size slider, panels sliding up
  over the story; the phone's Back button closes the editor without leaving the form, with drawn toolbar icons

## [0.9.100] - 2026-12-17

### Added

- Posts: when creating or editing a post with photos or videos, a *Diaporamas* section lists your saved slideshows;
  tick the ones the post should be in, untick to remove it. A slideshow's period widens to include the post; a post
  hidden by the slideshow's filters (photos or videos only, visibilities), or a full slideshow, is reported

## [0.9.99] - 2026-12-16

### Fixed

- Post share links: space between the photos or videos and the caption on the read-only page
- Publishing a post or a story: the back button of the published post no longer returns to the form already sent
  (the post replaces the form in the history, also on iPhone and iPad where pages load in full)

## [0.9.98] - 2026-12-16

### Added

- Multiple accounts: a long press on your avatar in the bottom bar (phone) opens the account switcher; a short tap
  still opens your profile

## [0.9.97] - 2026-12-16

### Added

- Several accounts signed in at once: *Changer de compte* in the menu lists the accounts signed in on the device,
  switches to one without a password, signs one out with its ×, and *Ajouter un compte* signs in to another
  (of this instance or Mastodon) while keeping the current one; *Tout déconnecter* signs them all out and revokes the
  Mastodon tokens. A kept account whose password changed, or whose Mastodon token was revoked, must sign in again

## [0.9.96] - 2026-12-16

### Added

- Post share links: a preview in WhatsApp, iMessage, Telegram, Messenger and other messaging apps (first photo or
  video image, title, start of the caption), through Open Graph tags and a JPEG preview image served while the link
  is valid; link preview bots no longer count as visits

## [0.9.95] - 2026-12-16

### Added

- Posts: *Partager par lien…* (share by link) in the menu of your own posts creates a secret link valid for 1, 7, 30
  or 90 days; people without an account open it on a read-only page (photos, videos, caption) and can download the
  original files, whatever the post's visibility; *Voir dans Socialize* leads to the post in the app (sign-in
  first if needed). Active links are listed with their expiry and number of visits, and can be revoked; they close
  when the post is archived and expired links are erased daily

## [0.9.94] - 2026-12-16

### Security

- Dependencies: Symfony updated to 8.1.15 and Symfony UX to 3.9.1, fixing the advisories reported by
  `composer audit` (HTTP client, HttpFoundation, HttpKernel, security, serializer, Live Components…)

## [0.9.93] - 2026-12-16

### Added

- Slideshows: a *Voir les publications* (see the posts) button, on each thumbnail of the slideshows screen and on the
  start screen above *Modifier les réglages*, shows the posts of a saved slideshow as a list, as in the feed, newest
  first, loading more while scrolling; same access as the player (share key included), and a post the viewer could
  not see elsewhere is shown without likes, comments or a link to its page

## [0.9.92] - 2026-12-12

### Security

- Dependencies: league/commonmark updated to 2.10.12, fixing three advisories (inefficient regular expressions and
  other issues reported by `composer audit`)

## [0.9.91] - 2026-12-12

### Added

- Notifications: people signed in with their Mastodon account can turn on device notifications too (*Notifications ›
  Sur cet appareil*, in the app installed on the home screen): new posts and stories of the local accounts they
  follow, likes, comments, mentions, follow requests and shared slideshows born here, with the same choice of what
  they receive; nothing is sent once they sign out (notifications)

## [0.9.90] - 2026-12-09

### Changed

- Slideshows: during a video with its own sound, the music keeps playing at a lower volume instead of stopping, and
  fades back to its normal volume with the next photo or silent video (on iPhone, music that cannot go through Web
  Audio is still muted during the video) (slideshow)

## [0.9.89] - 2026-12-07

### Added

- Slideshows: the slideshow cover is chosen in the settings grid, among the posts kept: show the wanted photo in a
  thumbnail and tap the round button next to its checkbox; the *Slideshows* screen uses it, and falls back to the
  first post kept when the cover is no longer part of the slideshow (slideshow)

## [0.9.88] - 2026-12-07

### Fixed

- Sessions are kept in the data volume (`SESSION_DIR`, `/data/sessions` in the image) and for 7 days of inactivity:
  an update or a long time on a form no longer makes its security check fail (CSRF error) (sessions)

## [0.9.87] - 2026-12-07

### Fixed

- Slideshows: a saved slideshow only keeps the checked posts of its period, so its cover and post count match what
  it shows; slideshows saved before are tidied once when the *Slideshows* screen opens (slideshow)
- Slideshows: two slideshows of the same account can no longer have the same title, and the settings form is only
  sent once, even on a double tap (slideshow)

## [0.9.86] - 2026-12-07

### Fixed

- Notifications: when the instance push keys can no longer be read (APP_SECRET changed, database restored from
  another instance), new keys replace them instead of breaking the Notifications page; devices subscribed with the
  old key are forgotten and unsubscribed, and push notifications are turned on again from that page (notifications)

## [0.9.85] - 2026-12-07

### Changed

- Slideshows: the *Slideshows* screen, as wide as the profile, shows slideshows as thumbnails, three per row: a
  darkened cover (the first photo of the slideshow) that starts it, the title, a round selection box at the top left
  and round action buttons at the bottom (slideshow)
- Slideshows: the *My slideshows* and *Shared with me* tabs only show when both have content (slideshow)
- Slideshows: deleting a slideshow is done from its edit screen, no longer from the list (slideshow)
- Slideshows: on the settings screen, a *View* card holds *Start the slideshow* and *Video for the TV*, and a *Save*
  card holds the title, the sharing field and the *Save the slideshow* main button (slideshow)

## [0.9.84] - 2026-12-07

### Changed

- Slideshows: the checkbox of each post in the settings grid is a round badge, filled with the accent color and a
  white check mark when checked (slideshow)

### Fixed

- Slideshows: tapping a post with several photos or videos in the settings grid checks or unchecks it again (the
  tap went to the hidden previous media arrow) (slideshow)

## [0.9.83] - 2026-12-07

### Added

- Administration: a *Delete* button, with a confirmation, on each invitation, whatever its state; a deleted pending
  invitation no longer works, and the account created with a used invitation is not affected (admin)

## [0.9.82] - 2026-12-07

### Added

- Slideshows: in *My slideshows*, each slideshow lists the accounts it is shared with (avatar and name) (slideshow)
- Slideshows: check several slideshows in *My slideshows* and share them at once with one or more accounts, from a
  *Share the selection* card shown as soon as one slideshow is checked (slideshow)
- Slideshows: a *Share with* field when saving a slideshow shares it right away with one or more accounts; the
  accounts it is already shared with are listed below it when editing (slideshow)
- Slideshows: the share screen accepts several accounts at once, separated by spaces (slideshow)
- Slideshows: on the settings screen, a post with several photos or videos is browsed with arrows or a swipe, and
  each thumbnail shows the post audience (public, followers, private, group names) at the bottom right (slideshow)

### Changed

- Slideshows: the start screen shows the title in large type over a darkened grid of the slideshow thumbnails, with
  *Start* and *Show on a TV* side by side and *Edit settings* below, smaller (slideshow)

### Fixed

- Slideshows: posts older than the 500 most recent ones can be chosen again: the settings grid loads the posts of the
  chosen period, reloaded when the dates change, and the player loads the chosen posts whatever their date
  (slideshow)

## [0.9.81] - 2026-12-06

### Fixed

- Slideshows: on phones, the buttons of the slideshow lists sit below the title in a two-column grid, instead of
  squeezing the title into a narrow column (slideshow)

## [0.9.80] - 2026-12-06

### Added

- Slideshows: in *My slideshows*, a *Delete* button on each slideshow, with a confirmation, instead of only at the
  bottom of its settings screen (slideshow)
- Slideshows: in *Shared with me*, *Remove from my list*, with a confirmation, ends the share for the recipient
  (slideshow)

## [0.9.79] - 2026-12-06

### Changed

- Profile: on tablets and computers, the whole header sits to the right of the profile picture, which is now as tall
  as the text: display name, username, the counters right below, then the fediverse handle with, on its right, *Edit
  profile* (or *Follow*; *Copy address* for a visitor), then the biography. Same header on the public profile (profile)
- Profile: the fediverse handle is copied with a copy icon inside its field, instead of a separate button (profile)

## [0.9.78] - 2026-12-06

### Added

- Slideshows: a *Slideshows* screen in the main menu, below *Create*, with two tabs, *My slideshows* and *Shared with
  me*; the menu entry and each tab only show once they have content. A slideshow is made from *Create › Slideshow*
  (same settings screen as before) and saved under a title with all its settings, to play it again as is, edit it or
  delete it (slideshow)
- Slideshows: sharing with accounts of this instance or of the fediverse. Sharing grants access to every photo and
  video of the slideshow, whatever their visibility. A local account gets a notification (in the app, and on its
  devices unless turned off in *Notifications › On this device*) and finds the slideshow in *Shared with me*; a
  fediverse account gets a private message with a link of its own that opens the slideshow without signing in,
  deleted when the share is removed. Accounts are suggested while typing, as for mentions (slideshow)

### Changed

- Slideshow: no longer opened from the profile button but from *Create › Slideshow*; the old address redirects there.
  The TV video moves under `/diaporamas/video` (slideshow)

## [0.9.77] - 2026-12-06

### Added

- Slideshow: a thumbnails button, to the right of “next”, shows every photo and video of the slideshow; the slideshow
  pauses while you choose, then resumes from the chosen one (slideshow)

### Changed

- Slideshow: quitting the player brings back the settings screen as it was at launch (period, visibilities, media,
  framing, order, checked posts and music), instead of the profile; the end screen offers *Modifier les réglages* and
  *Retour au profil* (slideshow)

## [0.9.76] - 2026-12-06

### Changed

- Profile: the header of a signed-in visitor now matches the public one. Display name, username, a button to copy the
  fediverse handle and the handle itself sit next to a larger profile picture; the counters, then the buttons (edit
  profile and slideshow on your own profile, follow on another one) and the biography span the full width below on
  mobile (profile)

## [0.9.75] - 2026-12-06

### Added

- Slideshow: "video for the TV". The server makes a video of the slideshow with ffmpeg (crossfades, Ken Burns, framing,
  post captions with colour emoji, background music), streamed in HLS while it is being made. The phone sends it to the
  TV over AirPlay (play, pause, and a carousel to restart from any photo) or plays it full screen through an HDMI
  adapter (carousel and track buttons to move between photos); one screen per mode, on the same video. Made in batches
  of a few slides, with bounded memory, and deleted after a few hours (slideshow)

### Fixed

- Slideshow: the player layout is computed again when the page becomes visible (slideshow)

## [0.9.74] - 2026-12-06

### Fixed

- Slideshow: the controls (next, previous, close…) work again after rotating an iPhone. The player page no longer
  scrolls, and after each rotation the page is brought back to the top and the player laid out again, so that the
  touch areas of the controls match their position on screen (slideshow)

## [0.9.73] - 2026-12-06

### Fixed

- Slideshow: no more stuttering video and music on iPhone. Videos are no longer routed through Web Audio (on iOS,
  this makes them stutter, along with every other sound of the audio context); on iPhone, a video's sound now
  switches in the middle of the crossfade, and only the music keeps its fades through Web Audio (slideshow)

## [0.9.72] - 2026-12-06

### Changed

- Slideshow: the visibility filter lists each of your groups ("Groupe : Amis"…) instead of a single "Groups" box; a
  post shared with several groups is kept if one of them is checked (slideshow)

## [0.9.71] - 2026-12-06

### Fixed

- Slideshow: smoother crossfades when the media is served over the network. During a video, the next video only
  starts downloading once the current one is fully loaded (or 8 s before its end); a video already at its start is
  no longer seeked when it appears; a video waits until it can play, not just until its first frame; photos and
  blurred backdrops are decoded ahead of time; outside iOS, the prepared video is no longer played in the background
  (slideshow)

## [0.9.70] - 2026-12-05

### Security

- web-token/jwt-library 4.3.1, used for Web Push: fixes for the security advisories published on 2026-11-29; Symfony
  HttpClient 8.1.13 (deps)

## [0.9.69] - 2026-12-05

A slideshow of your own posts, made to be shown on a TV.

### Added

- Slideshow: full-screen slideshow of your posts from your profile, with crossfades between photos and videos, a fade
  from and to black, a Ken Burns effect on photos and preloading of the next slide, videos included (web, docs)
- Slideshow: settings for the period, post visibility, media type, framing (whole photo or fill the screen), order, photo duration and
  captions, then a grid to check the posts to include (web, docs)
- Slideshow: background music picked from free music, faded out during videos with their own sound and replaced by a
  post's own music during its photos; fades also work on iPhone through Web Audio (web, docs)
- Slideshow: made for screen mirroring (HDMI, AirPlay, Cast): full screen where available, screen kept awake, videos
  kept in the page instead of being sent alone to the TV (web, docs)
- Media: whether a video has its own sound is recorded during conversion; for videos published before, the slideshow
  detects it once, and `app:media:detect-audio` fills it in for all of them (web)
## [0.9.68] - 2026-12-04

Install instructions that work on iPhone with Brave and Chrome.

### Fixed

- Install: Brave on iPhone and iPad can't add the app to the home screen; its instructions now copy the address and
  install from Safari (web, docs)
- Install: Chrome on iPhone gets a Safari fallback when "Add to Home Screen" is missing from the share sheet (web, docs)

## [0.9.67] - 2026-12-04

No install prompts inside the installed app.

### Changed

- Install: the "Installer l'app" menu entry and the login screen card are hidden when the app is opened from the
  home screen (web, docs)

## [0.9.66] - 2026-12-04

The login screen leads to the app install instructions.

### Added

- Login: an "Installer l'app sur votre téléphone" card below the login card opens the install instructions full
  screen, with a button back to the login screen; hidden in the installed app (web, docs)

### Changed

- Install: the `/installer` page is now public, shown without the menu to visitors (web)

## [0.9.65] - 2026-12-04

Install the app on your phone from a new menu.

### Added

- Install: new "Installer l'app" menu (animated phone icon) for every logged-in account; a direct install button when
  the browser supports it, otherwise step-by-step illustrated instructions, picked by phone (iPhone or iPad, Android)
  then browser (Safari, Chrome, Brave), with the detected device preselected (web)
- Help: new "Installing the app on your phone" chapter with every procedure (docs)

## [0.9.64] - 2026-12-03

Pinch to zoom on post photos and videos.

### Added

- Posts: pinch a photo or a video to zoom; in the feed the media grows under the fingers and goes back to its place on
  release, in the viewer the zoom stays (pinch, double-tap or double-click, trackpad) and the media can be moved
  around (web, docs)

## [0.9.63] - 2026-12-02

Shared post links lead to the login page instead of an error.

### Fixed

- Posts: a link to a post the visitor cannot see while logged out (followers, groups, private) now leads to the login
  page and back to the post, instead of a bare 404; the fediverse still gets a 404

## [0.9.62] - 2026-12-01

The Publications page opens on the Instance tab.

### Changed

- Publications: the Instance tab is shown by default; the Abonnements tab moves to `/?fil=abonnements` and the former
  `/?fil=instance` links keep working (web, docs)

## [0.9.61] - 2026-11-29

Mention suggestions and notifications in comments.

### Added

- Comments: account suggestions while typing a mention, as in captions (web, docs)
- Notifications: local accounts mentioned in a comment, written here or received from the fediverse, are notified
  and the notification opens the comment
- Push notifications: new "Mentions" choice, for mentions in a caption or a comment (enabled by default)

### Fixed

- Notifications: a mention in a comment no longer prevents the notification of a later mention in the caption

## [0.9.60] - 2026-11-27

Explanation when enabling notifications fails in Brave.

### Fixed

- Notifications: when enabling fails in Brave, the page explains how to turn on Google services for push
  messaging (web, docs)

## [0.9.59] - 2026-11-27

Play button also when the autoplay refusal is silent.

### Fixed

- Feed videos: the play button also appears when a visible video has not started after 3 seconds, since
  Safari in Low Power Mode may leave playback pending without reporting an error (web)

## [0.9.58] - 2026-11-27

Security updates of Symfony 8.1.12.

### Security

- Symfony 8.1.12: fixes for the security advisories published on 2026-11-25 (deps)

## [0.9.57] - 2026-11-27

Play button when video autoplay is refused.

### Fixed

- Feed videos: when the browser refuses autoplay, even muted (Low Power Mode on iPhone and iPad), a play
  button appears on the poster and starts the video in the feed with a tap (web)

## [0.9.55] - 2026-11-24

No port published by SSH deployments.

### Security

- SSH deployments no longer publish any port on the server: the instance is only reachable through
  its reverse proxy (deploy)

## [0.9.54] - 2026-11-24

Security updates of Live Components and Twig.

### Security

- Live Components 3.8.1 and Twig 3.31.1: fixes for the security advisories published on 2026-11-24
  (CVE-2026-133769, CVE-2026-133774, CVE-2026-133778 and others) (dependencies)

## [0.9.53] - 2026-11-24

Local HTTP port of SSH deployments limited to the server itself.

### Security

- SSH deployments publish the local HTTP port on 127.0.0.1 only: the instance is no longer reachable
  directly from the Internet, only through its reverse proxy (deploy)

## [0.9.52] - 2026-11-23

GitHub actions on Node 24.

### Changed

- GitHub workflows use the latest versions of their actions, which run on Node 24 (checkout, setup-python, Pages and
  Docker actions) (ci)

### Fixed

- Website: when the Pages deployment does not find the freshly uploaded site yet, it tries again 30 seconds later
  (ci)

## [0.9.51] - 2026-11-23

Thumbnails of small photos are no longer enlarged.

### Fixed

- The 4:5 grid thumbnails (240 to 720 px) no longer enlarge a photo smaller than their frame: they keep their format
  but stop at the largest 4:5 crop of the original, and the page offers a single size. Less processing and storage,
  same quality (media)

## [0.9.50] - 2026-11-23

Instagram import moved to the settings.

### Changed

- The Instagram import is no longer in the main menu: it starts from *Settings › Instagram*, which also shows an
  import in progress with a button to resume it (import)
- Accounts signed in with Mastodon and allowed to import see the Instagram settings tab with the import only; posting
  to Instagram stays reserved to local publishers (import)
- During an import, Settings stays highlighted in the menu, and the import pages have a button back to the settings
  (layout)

## [0.9.49] - 2026-11-23

Tests run in parallel.

### Changed

- `make test` runs the test suite in parallel with ParaTest, one process per core (`p=4` to set the number);
  `make test-serie` runs PHPUnit alone, `f=<filter>` to pick tests (tests)
- Each test process has its own database (SQLite file, or MariaDB database suffix) and its own test media folder
  (tests)
- The two federation history tests import a small photo, the others keep the full-size one that the offered image
  sizes depend on (tests)

## [0.9.48] - 2026-11-23

Faster continuous integration.

### Changed

- New `ci` target in the Dockerfile (PHP 8.5, extensions, ffmpeg, libvips and Node already installed): quality checks
  and tests run in this image, rebuilt only when the Dockerfile changes, instead of installing PHP and the media
  libraries on every run (build)
- The indicative test run on the next PHP version only runs when the CI is started by hand, no longer on version tags
  (build)

## [0.9.47] - 2026-11-23

Collapsible side menu.

### Added

- Side menu can be reduced with the panel icon to the right of the logo and expanded again with the one under the
  logo (the chevron turns); the choice is remembered by the device (layout)
- Reduced menu: icons only in landscape mode (name on hover), name under each icon in portrait mode (layout)
- On a large tablet in portrait mode (iPad Pro, 1024 to 1199 px), reducing the menu shows the suggestions column next
  to the feed (layout)

### Fixed

- Narrow side menu: the logo mark is shown again (layout)

## [0.9.46] - 2026-11-23

Labels in the narrow menu on tablets in portrait mode.

### Fixed

- Narrow side menu (between 768 and 1023 px, e.g. iPad in portrait mode): each icon now shows its label underneath,
  since a touch screen cannot hover to reveal it, and the unread notifications badge is shown on the bell (layout)

## [0.9.45] - 2026-11-22

Tabs on the home page, Local feed without tabs.

### Changed

- Home page "Publications": three tabs limited to the accounts you follow, "Abonnements" (all of them), "Instance"
  (accounts of this instance, with your own posts) and "Fédéré" (fediverse accounts); infinite scrolling stays in the
  chosen tab (feeds)
- "Local" page: no tab bar, still every public post of the accounts of this instance (feeds)

### Removed

- Public federated feed: `/federe` now redirects to the "Fédéré" tab of the home page (feeds)

## [0.9.44] - 2026-11-22

Invalid mail server setting no longer breaks pages.

### Fixed

- An invalid `MAILER_DSN` (for instance without `smtp://`) no longer causes an error 500 on the invitations page and
  the « forgotten password » page: the mailer is only built when an e-mail is sent, and a failure shows a message
  (accounts)

## [0.9.43] - 2026-11-21

Documentation of highlight covers.

### Changed

- User guide, wiki (Integrations) and README: Immich and Synology Photos also provide the cover image of a story
  highlight (documentation)

## [0.9.42] - 2026-11-21

Story highlights: removing a story works, several stories at once, chosen cover.

### Added

- Several stories featured at once: tick them on "Mes stories" (current or archived), pick a highlight or create one,
  then "Mettre à la une" (stories)
- Edit page for a highlight: title, cover image from the device, Immich or Synology Photos (cropped to a circle) or
  back to the automatic cover, and removal of its stories one by one (stories)

### Fixed

- Removing a story from a highlight is saved again; it only worked for the last story of the highlight (stories)
- Current stories restricted to groups now appear on "Mes stories", so they can be managed and removed from a
  highlight (stories)
- The "Partager vers Instagram" button no longer overflows story thumbnails (stories)

## [0.9.41] - 2026-11-21

Footer of public profiles.

### Changed

- The footer of a public profile now reads "Propulsé par socialize" and links to the project site, instead of the
  instance home page (profiles)

## [0.9.40] - 2026-11-20

Sign-in screen with two tabs, and forgotten password.

### Added

- Sign-in screen with two tabs: "Mastodon" (server and username without the @, links to create an account and to
  reset the password on the chosen server) and "socialize.example" (username or email, password); after an error the
  right tab reopens, otherwise the one last chosen on the device (accounts)
- Forgotten password for accounts of the instance: a signed link sent by email, valid for one hour and usable once,
  with sending limits; needs a real `MAILER_DSN` (accounts)
- Mastodon sign-in checks that the account exists on the server before leaving, and refills the fields after an
  error (Mastodon)

### Fixed

- Messages (Mastodon sign-in errors…) are shown on the home page reduced to the sign-in form (`HOME_LOGIN_ONLY`)

## [0.9.39] - 2026-11-20

Sending a post already online to Instagram.

### Added

- A post already online and never sent can go to Instagram afterwards: "Publier sur Instagram" in its ⋯ menu (feed,
  profile, post page), or the "Publier aussi sur Instagram" box of the edit page, unticked by default; with a video
  just added, sending waits until it is ready. The manual share becomes "Partager manuellement vers Instagram" (posts)

### Fixed

- Text posts are no longer offered for sending to Instagram, which only accepts photos and videos (posts)
- Compose page: the Instagram box no longer touches the music button (posts)

## [0.9.38] - 2026-11-20

Editing a text post.

### Fixed

- Editing a text post no longer asks for a photo: the edit page shows the same form as the "Texte" tab of the compose
  page, without media or music, and the text stays required (posts)

## [0.9.37] - 2026-11-20

Text posts.

### Added

- Text posts: the compose page has two tabs, "Photos et vidéos" and "Texte"; a text post has no photo or video, music
  or Instagram crosspost, and federates as an ordinary message. Also from the Mastodon compose page (posts)
- Text posts in the feed (text in place of the media, cut after six lines with "Afficher plus") and on their page;
  profiles have a "Photos" tab and a "Textes" tab, each with its count (feed, profile)
- Preview of the first link of a text post: site, title, description and image, read in the background through the
  client that refuses private network addresses; the image is copied to the instance. New command
  `app:link-previews:fetch` for text posts already present (posts)
- The profile of a fediverse account shows its recent posts even without followers here, and the follower, following
  and post counts given by its instance (federation)

### Changed

- Fediverse messages without photo or video are now kept as text posts; replies and boosts are still ignored
  (federation)

## [0.9.36] - 2026-11-19

Lighter container registry.

### Changed

- Container images are published without provenance attestations: each release now leaves only the tagged index and
  the amd64 and arm64 images in the registry (release)

## [0.9.35] - 2026-11-19

Website in French, and why self-host.

### Added

- The website is available in French (`fr/`), with an FR / EN switch, hreflang links, and the guide and wiki in the
  page's language (website)
- A new illustrated, animated section before installation explains why to host your own photo and video network:
  the journey of a photo (big platform or at home), four reasons, the fediverse, and security at home with what
  Socialize does and what is up to you (website)

### Changed

- The install command moves from the top of the page to a band after that section (website)

## [0.9.34] - 2026-11-19

Notification icons.

### Changed

- Notifications are marked as read with an eye icon (also on "mark all as read"), and back as unread with a
  crossed-out eye (notifications)

## [0.9.33] - 2026-11-19

Appearance for Mastodon accounts.

### Added

- People signed in with Mastodon choose their theme and media filter here, in *Apparence* (menu), like local
  accounts; their other settings stay on their server (settings)

### Fixed

- The website image under the install command is no longer squashed on mobile (website)

## [0.9.32] - 2026-11-19

Follower approval for Mastodon accounts.

### Fixed

- A Mastodon account signed in here that followed a local account approving its followers was followed straight away;
  its request now waits for the account's approval, with its notification, like a local account's (Mastodon)

## [0.9.31] - 2026-11-19

No black screen before videos.

### Fixed

- A feed video no longer shows a black screen while it loads: the player stays invisible over the poster and appears
  at its first frame actually displayed (feed)

### Changed

- The video player is prepared as soon as the video is 25% visible, so loading starts earlier; it still plays at 60%
  and is removed off screen, one or two players at most (feed)

## [0.9.30] - 2026-11-19

Mastodon accounts: followers and notifications.

### Added

- A Mastodon account signed in here accepts or refuses follow requests coming from here, and removes followers,
  through its Mastodon server, which tells the follower over federation (Mastodon)
- Mastodon accounts signed in here get the same notifications as local accounts (likes, comments, mentions, follow
  requests) and find them in the menu; device notifications remain those of their Mastodon app (notifications)

### Changed

- The "approves followers" setting of remote accounts is read from their actor (manuallyApprovesFollowers); an Accept
  or Reject received from the followed account clears the notification of the request (federation)
- The administrators' notification of a first Mastodon sign-in leads to the account's profile, without asking to
  grant rights (administration)

## [0.9.29] - 2026-11-19

Videos on iPhone.

### Fixed

- Videos of the feed no longer stay black on iPhone: the page holds no video player any more, only the poster and the
  address of the video; the player is created when the video is visible and removed as soon as it is not, so there is
  never more than one at a time (Safari on iPhone left videos black beyond a few players, and three pages of the feed
  held more than a hundred) (feed)

### Changed

- The media filter of lists is a translucent veil on videos too: no CSS filter left in lists (feed)

## [0.9.28] - 2026-11-19

Screens refreshed after forms again.

### Fixed

- After signing in, following a suggested account or accepting a follow request, the screen stayed unchanged: the
  feed and the profile answered the redirected form with the "next page" stream instead of the page. The next page is
  now requested with its own header, and every other request gets the full page (feed, profile)

## [0.9.27] - 2026-11-19

Reliable post lists on mobile.

### Fixed

- Videos and photos no longer turn black after scrolling the feed on iPhone: list photos are softened by a
  translucent veil instead of a CSS filter, and buttons over media no longer blur what is behind them (one graphics
  layer less per image) (feed)
- A video released far from the screen gets its poster and preloading back when it returns, instead of staying black
  (feed)

### Changed

- Feeds and profile grids are a single flat list: the next page is requested 1.5 screens ahead as a Turbo Stream,
  one request at a time, with a "Retry" button when the network drops and an automatic retry once it is back
  (feed, profile)
- Next pages only render their posts: no suggestions, stories or profile header computed for them (feed, profile)

## [0.9.26] - 2026-11-18

Photos on iPhone.

### Fixed

- After a few pages of the feed, Safari on iPhone no longer showed photos (grey frames): only the photo shown in a
  carousel and its neighbours are loaded, and posts more than two screens away release their photos and videos,
  loaded again when they come back (feed)
- Very dense phone screens (3x) get the copy meant for 2x screens: half the memory and data, with no visible
  difference (feed)

### Changed

- New videos are capped at 3.5 Mbit/s, so they start faster on mobile networks (media)

## [0.9.25] - 2026-11-18

Faster feeds.

### Added

- Images received from the fediverse (and the posters of their videos) are copied to the instance in the background,
  in the same sizes as local photos, instead of being loaded full size from their original server; the original
  address is still used until the copy is made or if it fails. Videos stay on their instance (federation)
- `app:media:cache-remote` queues the copies of media received before this version (console)

### Changed

- The home feed reads the posts of the followed accounts through an index instead of scanning the whole posts table,
  fediverse posts included (feed)
- Comment previews of a feed page are loaded with a single query (feed)
- Compiled assets are cached by the browser for a year (`immutable`), so opening the app no longer revalidates every
  script (deployment)
- Stimulus controllers only used by forms, stories, settings, administration and imports are loaded on demand (ui)

### Fixed

- The *Instance* block next to the feeds is read again on every request in worker mode: a change made in the
  administration is no longer hidden by threads that read the old text (admin)

## [0.9.24] - 2026-11-18

User guide.

### Added

- User guide in English and French, written once in `docs/guide` and published in the app (`/aide`, readable without
  an account, administration chapter for administrators), on the wiki and on the website (`guide/`) (docs)
- Discreet *Aide* link under the menu and small *?* next to page titles, leading to the matching part of the guide (ui)
- `make guide` builds the wiki and website pages of the guide locally (docs)

### Changed

- The *User Guide* and *Guide d'utilisation* wiki pages are now generated from `docs/guide` (docs)

## [0.9.23] - 2026-11-18

Test fix.

### Fixed

- The test of web addresses without `http(s)://` uses a neutral domain: it failed in the CI of the exported
  repository (tests)

## [0.9.22] - 2026-11-18

Scrolling tabs on desktop.

### Fixed

- Settings and administration tabs that do not fit are reachable with a mouse: arrows on the edges when tabs are
  hidden, and the mouse wheel scrolls the strip (ui)

## [0.9.21] - 2026-11-18

Password change.

### Added

- *Réglages › Mot de passe*: people change their own password with the current one; other sessions and remembered
  devices are signed out, the current one stays signed in (settings)

## [0.9.20] - 2026-11-18

Follow requests.

### Added

- Profile setting to approve follow requests oneself: new followers, local or from the fediverse, wait for approval
  (`manuallyApprovesFollowers`); a *Demandes* page to accept or refuse them, notifications in the app and on devices;
  unticking the setting accepts the pending requests (social)

## [0.9.19] - 2026-11-18

Links in captions.

### Added

- Web addresses in captions, comments and bios become links, with or without `http(s)://`, shortened for display
  and federated in the Mastodon format (posts)
- `app:federation:refresh` sends the current content of an account's posts to the fediverse under their id, keeping
  their reactions; by default only posts whose caption contains a web address (federation)

### Fixed

- A `#fragment` or an `@name` inside a web address is no longer taken for a hashtag or a mention (posts)

## [0.9.18] - 2026-11-18

Composer lock file fix.

### Fixed

- `composer.lock` is in sync with `composer.json`: `composer validate --strict` passes again (ci)

## [0.9.17] - 2026-11-18

Open source release.

### Added

- Open source release under the AGPL-3.0, with a one-line installer (`install.sh`)
- Bilingual documentation (English and French) in the wiki, website with screenshots and demo video
- GitHub Actions: CI, multi-architecture release images on GHCR, website and wiki publishing
- Contributing guide, code of conduct, security policy, issue and pull request templates

### Fixed

- Restore border-box sizing on every element: the full-screen viewer no longer overflows the screen (ui)
- Pass SortDirection instead of 'ASC' / 'DESC' strings to Doctrine (db)

## [0.9.16] - 2026-11-18

Media filter and responsive image sizes.

### Added

- Per-user media filter in feeds and grids (settings)

### Changed

- Media filter slightly darkens instead of brightening (settings)
- Responsive image sizes to reduce shimmering in feeds and grids (media)

## [0.9.15] - 2026-11-17

Per-user interface themes.

### Added

- Per-user interface theme (settings)
- Instant preview of the selected theme (settings)
- Automatic theme uses Night violet in dark mode (theme)

### Changed

- Remove the colored side border on primary buttons (buttons)
- Plain outline around theme previews (settings)

## [0.9.14] - 2026-11-17

Readable Instagram status in the story viewer.

### Fixed

- Readable Instagram status in the viewer (stories)

## [0.9.13] - 2026-11-17

Wide menu on iPad, Instagram status of stories.

### Added

- Wide menu from 1024 px (iPad landscape) (ui)
- Instagram delivery status for the author (stories)

## [0.9.12] - 2026-11-17

Landscape media frame on iPad.

### Fixed

- Full-width media frame in landscape on iPad (feed)

## [0.9.11] - 2026-11-17

Smoother scrolling on iPad.

### Fixed

- No jumping posts while scrolling on iPad (feed)

## [0.9.10] - 2026-11-17

Maintenance release.

## [0.9.9] - 2026-11-17

Mastodon account mentions.

### Added

- A second "@" switches to fediverse accounts (mentions)
- Suggest the typed Mastodon address (mentions)

## [0.9.8] - 2026-11-17

Instagram verification removed, documentation.

### Removed

- Drop Instagram account verification (mentions)

### Documentation

- Mentions, profile, instance block and notifications

## [0.9.7] - 2026-11-17

Instagram mention verification fixes.

### Fixed

- Resume after reconnecting, log refusals, diagnostics (mentions)

## [0.9.6] - 2026-11-17

Mentions in captions.

### Added

- Local, fediverse and Instagram mentions in captions (mentions)
- Suggestions as soon as "@" is typed (mentions)
- Verify Instagram accounts through the unified login (mentions)
- Network badges, dismiss until Ctrl+Space (mentions)

### Changed

- Monochrome icons (mentions)
- Mastodon elephant for local and fediverse accounts (mentions)

## [0.9.5] - 2026-11-17

Instance block and new account notifications.

### Added

- Editable Markdown instance block with toolbar (admin)
- Notify administrators of new accounts (notifications)

## [0.9.4] - 2026-11-17

Profile cover and menu.

### Added

- Cover image, admins can change an account picture (profile)
- Crop the picture, repositionable and shorter cover (profile)
- Home becomes "Posts" without the feed tab bar (ui)

### Changed

- Move cropping columns to their own migration (db)

## [0.9.3] - 2026-11-16

Fediverse audience rules, account deletion, private Mastodon accounts.

### Added

- Only public and followers-only posts reach the fediverse (federation)
- Delete an account or revoke a Mastodon account's access (admin)
- New Mastodon accounts are private by default (mastodon)

## [0.9.2] - 2026-11-16

One-click mastodon.social and Mastodon account creation.

### Added

- One-click mastodon.social, other servers still possible (mastodon)
- Create a Mastodon account from the login screen (mastodon)

## [0.9.1] - 2026-11-16

Fix the Mastodon sign-in button.

### Fixed

- Submit the login form without Turbo (mastodon)

## [0.9.0] - 2026-11-16

Sign in with a Mastodon account.

### Added

- Sign in with a Mastodon account (mastodon)
- Likes, comments and follows through the Mastodon API (mastodon)
- Publish photos and videos to one's Mastodon account (mastodon)
- Import an Instagram archive into a Mastodon account (mastodon)

### Documentation

- Design note for signing in with a Mastodon account
- Plan Mastodon sign-in (roadmap)
- Make Mastodon sign-in the next milestone (roadmap)

## [0.8.7] - 2026-11-16

Live Photos from Immich and Synology Photos.

### Added

- Live Photos with still thumbnail, animated preview and version choice (libraries)
- Animate Live Photos on hover or long press (libraries)

## [0.8.6] - 2026-11-16

Web Push delivery fix.

### Fixed

- Provide an HTTP client to the push sender (notifications)

## [0.8.5] - 2026-11-16

Web Push notifications.

### Added

- Web Push for posts, stories, likes and comments (notifications)

## [0.8.4] - 2026-11-16

Instagram retry and deletion, public profile, fediverse reordering.

### Added

- Retry, keep the permalink and follow deletions (instagram)
- Public profile without menu, copyable address and "Powered by" (profile)
- Reorder an account's posts chronologically (federation)

### Fixed

- Show default Instagram rules once enabled (settings)
- Editing a post without changing its date no longer re-sends it (federation)
- Accept Live Photos and multi-file items (synology)

## [0.8.3] - 2026-11-16

Unified Meta login, Instagram afterwards, profile grid fix.

### Added

- Publish an existing post afterwards (instagram)
- Link to the connection from compose, app id help (instagram)
- Unified Meta login for recent Meta apps (instagram)

### Fixed

- Flat grid to unblock scrolling on iPhone (profile)

## [0.8.2] - 2026-11-13

Notifications.

### Added

- Notify received likes and comments (notifications)

### Fixed

- Center the initial in the default avatar (likes)

## [0.8.1] - 2026-11-13

Per-account Meta application.

### Added

- Per-account Meta application settings (instagram)

## [0.8.0] - 2026-11-13

Crossposting to Instagram.

### Added

- Remember the crosspost request on posts and stories (crosspost)
- Instagram connection, rules and publishing (crosspost)
- "Share to Instagram" button and documentation (instagram)

### Fixed

- Readable tabs on desktop and mobile (settings)

## [0.7.12] - 2026-11-13

4:5 frame, likes list, Create button, story bar and publication date.

### Added

- 4:5 frame covered by the media for every post (posts)
- Clickable position dots (carousel)
- "Create" button with a choice between post and story (ui)
- Hide the story bar when there is nothing to watch (feed)
- See who liked a post from the counter (posts)
- Editable publication date (admin)

### Fixed

- Reliable double-tap like, videos included (likes)

## [0.7.11] - 2026-11-13

Uncropped media, pending video posts, groups federation and app icon.

### Added

- Show media uncropped with carousel dots below (posts)
- Full photos and videos on desktop (viewer)
- Same 4:5 frame for every post on mobile (posts)
- Hold video posts during conversion, progress on the profile (posts)
- Home screen icon for iPhone, iPad and Android (pwa)

### Fixed

- Federate group membership changes (groups)

## [0.7.10] - 2026-11-12

Fediverse: visibility changes and deletions propagated.

### Added

- App:federation:resync command for stale copies (federation)

### Fixed

- Changing a post audience withdraws and republishes it (federation)

## [0.7.9] - 2026-11-12

Synology Photos and large library previews.

### Added

- Publish from a Synology Photos library (synology)
- Large preview with navigation between media (libraries)
- Thumbnail selects, magnifier opens the preview (libraries)
- Magnifier on selected media (compose)
- Remove a media from the selected media preview (compose)

### Changed

- Shared foundation for external photo libraries (media)

### Fixed

- Reliable infinite scroll (libraries)

## [0.7.8] - 2026-11-12

Administration: change an account password.

### Added

- Change an account password (admin)

## [0.7.7] - 2026-11-12

Publishing and import permissions, music on mobile.

### Added

- Publishing permission granted by administrators (admin)
- Instagram import permission granted by administrators (admin)
- Animated equalizer on the cover during preview (music)

### Fixed

- Keep the accounts and permissions table within the page (admin)
- Instagram import requires the publishing permission (admin)
- Readable results list on mobile (music)

## [0.7.6] - 2026-11-12

Videos: preload the first video of the page.

### Changed

- Preload the first video of the page (video)

## [0.7.5] - 2026-11-12

Navigation: full page loads on iPhone and iPad.

### Fixed

- Full page loads on iPhone and iPad for video autoplay (navigation)

## [0.7.4] - 2026-11-12

Videos: autoplay after Turbo navigation on iPhone.

### Fixed

- Recreate videos after a Turbo navigation to allow autoplay (iPhone) (video)

## [0.7.3] - 2026-11-12

Videos: playback when returning to the home page.

### Fixed

- No playback in Turbo previews nor on removed videos (iPhone) (video)

## [0.7.2] - 2026-11-11

Videos: playback after Turbo navigation in Safari.

### Fixed

- Play after a Turbo navigation in Safari (iPhone) (video)

## [0.7.1] - 2026-11-11

Videos: no black screen when navigating back.

### Fixed

- No black screen when navigating back (iPhone) (video)

## [0.7.0] - 2026-11-11

Audience groups, media viewer and admin-created accounts.

### Added

- Create accounts from the administration area (admin)
- No minimum password length for admin-created accounts (admin)
- Audience groups model, access rules and federation (groups)
- Settings, visibility picker and badges (groups)
- Default and per-post group for Instagram imports (groups)
- Full-screen media viewer for photos and videos (posts)

### Fixed

- Hide arrows on the first and last media (carousel)

## [0.6.8] - 2026-11-11

Full mobile menu.

### Added

- Full menu (logout, search, import, admin, theme) (mobile)

## [0.6.7] - 2026-11-11

Invitations and fixed zoom on mobile.

### Added

- Invitations by e-mail or link (admin)

### Fixed

- Disable page zoom on iPhone (mobile)

## [0.6.6] - 2026-11-11

Videos playable in desktop browsers.

### Fixed

- Advertise converted videos as MP4 (media)

## [0.6.5] - 2026-11-11

Announce imported posts and members-only instances.

### Added

- App:import:announce announces quietly imported posts (import)
- Login-only home page for visitors (HOME_LOGIN_ONLY)
- Members-only instance closes public feeds and sign-up to visitors
- Members-only instance closes search and login page, menu-less profiles

## [0.6.4] - 2026-11-11

Priority queues, dedicated workers and version display.

### Added

- Show the version number at the bottom of the side menu (ui)
- Priority queues, dedicated workers and instance outbox (messenger)

## [0.6.3] - 2026-11-10

Compose project naming.

## [0.6.2] - 2026-11-10

MariaDB as the recommended production database.

## [0.6.1] - 2026-11-10

Full Instagram archive analysis and Instagram mentions.

### Added

- Link mentions in imported posts to Instagram profiles (import)

### Fixed

- Analyse full Instagram archives without running out of memory (import)

## [0.6.0] - 2026-11-10

Immich integration and free music (Openverse).

### Added

- Publish from an Immich library (immich)
- Jump to a date in the library (immich)
- Free music on posts and stories (Openverse) (music)
- Proxied previews without storage, copy on publish (music)
- Search in a centered modal on desktop (music)
- Show cover art in search results (music)
- Favorite tracks, suggested when the search opens (music)

### Changed

- Chain previews without waiting on the session lock (music)
- Rely on the global hidden rule (music)

### Fixed

- Hide the date picker when an album is selected (immich)
- Center every modal dialog in the viewport (ui)
- Keep elements with the hidden attribute hidden (ui)
- Show favorites again when the search is cleared (music)

## [0.5.0] - 2026-11-09

Instagram archive import.

### Added

- Import an Instagram archive (import)

## [0.4.1] - 2026-11-06

Post menu, sharing, comments, followers lists and archives.

### Added

- Post menu, sharing sheet and inline comments (posts)
- Followers and following lists, removal by the owner (profile)
- Archive posts and browse archived stories

### Fixed

- Menu links, spacing, copy feedback and windowed video player (feed)

## [0.4.0] - 2026-11-05

ActivityPub federation with Mastodon and Pixelfed.

### Added

- ActivityPub federation with Mastodon and Pixelfed (federation)
- Edit posts, append media and reorder them (posts)
- Log exchanges with remote instances (federation)
- Add video thumbnails (icon) to attachments (federation)
- Instagram-like video playback and edge-to-edge posts on mobile (feed)
- Backfill recent posts when following a remote account (federation)
- Scrollable feed opened on the selected post, remote video thumbnails (profile)

### Fixed

- Enable SQLite foreign keys only on SQLite (db)
- Apply the foreign keys middleware closest to the driver (db)
- Run SQLite migrations without foreign keys (db)
- Resolve the instance actor through WebFinger (federation)
- Use a new Note id after a post was withdrawn (federation)
- Add a silent audio track to videos without sound (media)

## [0.3.0] - 2026-11-04

Stories, story viewer, highlights and archives.

### Added

- Stories, story viewer, highlights and archives
- Change passwords and read them from standard input (console)

### Fixed

- Restore the preview of selected media (compose)
- Fix media previews and allow login with a username (compose)

## [0.2.0] - 2026-11-03

Accounts, photo and video posts, feed and profile.

### Added

- Accounts, photo and video posts, feed and profile
- Create the administrator from the command line (console)

## [0.1.0] - 2026-11-02

Project foundation.

[Unreleased]: https://github.com/sadjo/socialize/compare/v0.9.24...HEAD
[0.9.24]: https://github.com/sadjo/socialize/compare/v0.9.23...v0.9.24
[0.9.23]: https://github.com/sadjo/socialize/compare/v0.9.22...v0.9.23
[0.9.22]: https://github.com/sadjo/socialize/compare/v0.9.21...v0.9.22
[0.9.21]: https://github.com/sadjo/socialize/compare/v0.9.20...v0.9.21
[0.9.20]: https://github.com/sadjo/socialize/compare/v0.9.19...v0.9.20
[0.9.19]: https://github.com/sadjo/socialize/compare/v0.9.18...v0.9.19
[0.9.18]: https://github.com/sadjo/socialize/compare/v0.9.17...v0.9.18
[0.9.17]: https://github.com/sadjo/socialize/compare/v0.9.16...v0.9.17
[0.9.16]: https://github.com/sadjo/socialize/compare/v0.9.15...v0.9.16
[0.9.15]: https://github.com/sadjo/socialize/compare/v0.9.14...v0.9.15
[0.9.14]: https://github.com/sadjo/socialize/compare/v0.9.13...v0.9.14
[0.9.13]: https://github.com/sadjo/socialize/compare/v0.9.12...v0.9.13
[0.9.12]: https://github.com/sadjo/socialize/compare/v0.9.11...v0.9.12
[0.9.11]: https://github.com/sadjo/socialize/compare/v0.9.10...v0.9.11
[0.9.10]: https://github.com/sadjo/socialize/compare/v0.9.9...v0.9.10
[0.9.9]: https://github.com/sadjo/socialize/compare/v0.9.8...v0.9.9
[0.9.8]: https://github.com/sadjo/socialize/compare/v0.9.7...v0.9.8
[0.9.7]: https://github.com/sadjo/socialize/compare/v0.9.6...v0.9.7
[0.9.6]: https://github.com/sadjo/socialize/compare/v0.9.5...v0.9.6
[0.9.5]: https://github.com/sadjo/socialize/compare/v0.9.4...v0.9.5
[0.9.4]: https://github.com/sadjo/socialize/compare/v0.9.3...v0.9.4
[0.9.3]: https://github.com/sadjo/socialize/compare/v0.9.2...v0.9.3
[0.9.2]: https://github.com/sadjo/socialize/compare/v0.9.1...v0.9.2
[0.9.1]: https://github.com/sadjo/socialize/compare/v0.9.0...v0.9.1
[0.9.0]: https://github.com/sadjo/socialize/compare/v0.8.7...v0.9.0
[0.8.7]: https://github.com/sadjo/socialize/compare/v0.8.6...v0.8.7
[0.8.6]: https://github.com/sadjo/socialize/compare/v0.8.5...v0.8.6
[0.8.5]: https://github.com/sadjo/socialize/compare/v0.8.4...v0.8.5
[0.8.4]: https://github.com/sadjo/socialize/compare/v0.8.3...v0.8.4
[0.8.3]: https://github.com/sadjo/socialize/compare/v0.8.2...v0.8.3
[0.8.2]: https://github.com/sadjo/socialize/compare/v0.8.1...v0.8.2
[0.8.1]: https://github.com/sadjo/socialize/compare/v0.8.0...v0.8.1
[0.8.0]: https://github.com/sadjo/socialize/compare/v0.7.12...v0.8.0
[0.7.12]: https://github.com/sadjo/socialize/compare/v0.7.11...v0.7.12
[0.7.11]: https://github.com/sadjo/socialize/compare/v0.7.10...v0.7.11
[0.7.10]: https://github.com/sadjo/socialize/compare/v0.7.9...v0.7.10
[0.7.9]: https://github.com/sadjo/socialize/compare/v0.7.8...v0.7.9
[0.7.8]: https://github.com/sadjo/socialize/compare/v0.7.7...v0.7.8
[0.7.7]: https://github.com/sadjo/socialize/compare/v0.7.6...v0.7.7
[0.7.6]: https://github.com/sadjo/socialize/compare/v0.7.5...v0.7.6
[0.7.5]: https://github.com/sadjo/socialize/compare/v0.7.4...v0.7.5
[0.7.4]: https://github.com/sadjo/socialize/compare/v0.7.3...v0.7.4
[0.7.3]: https://github.com/sadjo/socialize/compare/v0.7.2...v0.7.3
[0.7.2]: https://github.com/sadjo/socialize/compare/v0.7.1...v0.7.2
[0.7.1]: https://github.com/sadjo/socialize/compare/v0.7.0...v0.7.1
[0.7.0]: https://github.com/sadjo/socialize/compare/v0.6.8...v0.7.0
[0.6.8]: https://github.com/sadjo/socialize/compare/v0.6.7...v0.6.8
[0.6.7]: https://github.com/sadjo/socialize/compare/v0.6.6...v0.6.7
[0.6.6]: https://github.com/sadjo/socialize/compare/v0.6.5...v0.6.6
[0.6.5]: https://github.com/sadjo/socialize/compare/v0.6.4...v0.6.5
[0.6.4]: https://github.com/sadjo/socialize/compare/v0.6.3...v0.6.4
[0.6.3]: https://github.com/sadjo/socialize/compare/v0.6.2...v0.6.3
[0.6.2]: https://github.com/sadjo/socialize/compare/v0.6.1...v0.6.2
[0.6.1]: https://github.com/sadjo/socialize/compare/v0.6.0...v0.6.1
[0.6.0]: https://github.com/sadjo/socialize/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/sadjo/socialize/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/sadjo/socialize/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/sadjo/socialize/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/sadjo/socialize/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/sadjo/socialize/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/sadjo/socialize/releases/tag/v0.1.0
