# State: cloud storage for podcast audio and recordings, 2026-12-12

Branch `cloud-storage`:
- Composer: `league/flysystem-aws-s3-v3` ^3.0, with the owner's OK.
- Migration `2026_12_28_100001_add_cloud_file_storage`: media_settings `file_storage`, `cloud_credentials`
  (encrypted), `storage_note`; `podcast_episodes.audio_in_cloud`; `sermons.recording_in_cloud`.
- `App\Domain\Media\MediaFiles`: settings, check, summary, moving files, serving (local with byte ranges, or a
  redirect to a 6-hour signed link), storing uploads, and taking a recording into the cloud.
- API: `PUT media/file-storage`, `POST media/file-storage/check`, `POST media/file-storage/move`; `storage` in
  `GET media/options` (church-wide media managers only).
- Web: Live services → File storage… dialog. The shared form column no longer squashes its children.
- Docs: `docs/install-requirements.md`, the cloud storage section.

Next: a round trip against MinIO (needs the owner's OK to download), then part 11, the member app.
