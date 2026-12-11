# The church's own cloud storage for podcast audio and recordings (2026-12-12)

## Asked
The owner approved adding Laravel's S3 driver (`league/flysystem-aws-s3-v3`, which brings the AWS SDK for PHP). It
was installed at 3.35.3 with the AWS SDK at 3.413.2, and `composer audit` found no advisories. It is part of the paid
`media` extra, like the rest of part 10.

## Decided
- **S3 and S3-compatible services**, from one set of details: service address (empty for Amazon S3), region, bucket,
  access key and secret. With an address, Zoe uses path-style addresses, which every S3-compatible service accepts
  (MinIO needs them). The details are encrypted, and never shown back or put in the audit trail; the screen says only
  whether each secret is filled in, and an empty box keeps the saved one.
- **Each file records where it lives** (`audio_in_cloud`, `recording_in_cloud`). Changing where new files go never
  breaks an address, and old files keep working from where they are.
- **Zoe's addresses stay the same** (the podcast feed's enclosures, the sermon video). For a file in the cloud they
  answer with a redirect to a link signed for 6 hours (long enough for a whole service with pauses). The redirect
  itself may be kept for 5 minutes only. Podcast apps and browsers follow redirects, and the byte ranges for seeking
  then go straight to the storage.
- **The bucket stays private.** Nothing needs to be public, so a church cannot leak its files by a wrong bucket setting.
- **The check does what listeners will do:** it writes a small file, reads it back, fetches it through a signed link
  and removes it. A wrong clock, region or address shows up there rather than on a listener's phone.
- **Uploads go straight to the chosen place.** If the cloud refuses an upload, the person is told why, and nothing is
  kept.
- **A fetched recording goes to the cloud after it is fetched.** If the cloud refuses, it stays on the server with a
  note ("Kept on this server: …"), so a recording is never lost to a storage problem.
- **Moving files** is one action in either direction. It runs after the answer has gone to the person (Zoe has no
  queue worker), one file at a time: copy, check the size, record the move (audited), remove the old copy. It notes
  how far it got, and a failure stops it and says why. A lock stops two moves at once.
- **Podcast artwork stays on the server:** it is small and is read on every feed refresh.
- **The storage's errors are put in words an administrator can act on:** refused keys, no such bucket, wrong region,
  or not reachable.

## Also fixed
- In a dialog taller than the screen, the shared form column squashed its children to their minimum height. A
  two-line message bar overlapped the next field (seen in the File storage dialog in the browser). Children of the
  form column now keep their height, and the column scrolls.

## Proof
- `CloudStorageTest` (6 tests): the details and secrets; real S3 signing; the check; podcast audio in the cloud with
  the feed's address unchanged; a recording into the cloud, and kept on the server when refused; moving both ways.
  The signing test uses the real S3 driver: presigning happens without the network, and it shows the R2 address in
  path style and Amazon's in virtual-host style.
- Web tests: choosing the cloud and checking it, and moving the files.
- Browser (dark mode, temporary test church, wiped afterwards): the dialog, its hints, the secret not shown back,
  and the "could not reach" message for an address with nothing behind it.
- **Not yet run:** a round trip against a real S3-compatible server. Done on 2026-12-11 with SeaweedFS (MinIO's free
  server had been archived): see 2026-12-11-s3-live-test.md.
