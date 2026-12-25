# SBG BZU — S3 and CloudFront media migration

## Architecture

- MySQL remains on the EC2 instance.
- The S3 bucket remains private: `sbgbzu-static-assets-2026-897656` in `ap-south-1`.
- CloudFront distribution: `d2vlq4pe1g2xnk.cloudfront.net`.
- CloudFront origin path is `/website` and the origin uses Origin Access Control (OAC).
- Public website images are stored as S3 keys under `website/public/images/...`.
- Browser URLs are `https://d2vlq4pe1g2xnk.cloudfront.net/public/images/...`.
- Database image values remain relative paths such as `public/images/uploads/example.jpg`; `includes/storage.php` resolves them to CloudFront URLs.
- This migration does not configure database backups. No daily database backup job is required.

## EC2 role permissions

The EC2 instance profile role `sbgbzu-ec2-s3-assets-role` must have:
- `s3:PutObject` for `arn:aws:s3:::sbgbzu-static-assets-2026-897656/website/public/images/*`.
- `s3:GetObject` for the same object prefix if the application needs to read objects directly.
- `s3:ListBucket` scoped to the bucket with an `s3:prefix` condition for `website/public/images/*` if operational listing is required.

Do not grant public access, do not enable ACLs, and do not add `s3:PutObjectAcl`. Keep Block Public Access enabled and keep Object Ownership as Bucket owner enforced. If the bucket uses a customer-managed KMS key, its key policy must also permit the EC2 role to encrypt objects.

## PHP and Nginx upload limits

Each image is validated and capped at 12 MiB by the PHP helper. This allows 8–9 MB originals without resizing. Multiple images require a larger request limit.

Before deployment, configure the active PHP-FPM 8.5 pool/php.ini with:
- `file_uploads = On`
- `upload_max_filesize = 12M`
- `post_max_size = 150M`
- `max_file_uploads = 30`
- `max_input_time = 300`
- `max_execution_time = 300`

Configure the active Nginx server block with:
```nginx
client_max_body_size 150M;
```

Validate configuration before reload:
```bash
sudo php-fpm8.5 -i | grep -E 'upload_max_filesize|post_max_size|max_file_uploads|max_input_time|max_execution_time'
sudo nginx -t
```
The exact PHP-FPM binary/configuration path should be confirmed on the target EC2 host before editing. Restart/reload PHP-FPM and Nginx only during an approved deployment window.

## Application requirements

- PHP-FPM must be able to execute the AWS CLI as the web-server user and use the EC2 instance profile role without static AWS credentials.
- The application uses argument-array `proc_open` calls (not shell command strings) to invoke `aws s3 cp`.
- Test AWS CLI availability and S3 write permission as the actual PHP-FPM user before accepting production uploads.
- New images are stored under random object names and retain their original bytes. The application does not resize or recompress images.
- Accepted image formats: JPEG, PNG, WebP, and GIF. Arbitrary SVG uploads are intentionally rejected.
- The helper caps each file at 12 MiB. The combined request cap is controlled by PHP and Nginx.
- Do not store attendee cards or other private documents under the public image prefix.

## Existing asset migration

The EC2-to-S3 website sync was already performed during setup. For any later image-only reconciliation, first inspect the dry run:
```bash
sudo aws s3 sync /var/www/sbg/public/images/ s3://sbgbzu-static-assets-2026-897656/website/public/images/ --dryrun --exclude "attendee_cards/*" --exclude "attendee_card_template.jpg"
```
Only after reviewing the output, run the same command without `--dryrun`. Do not use `--delete` during initial migration. Keep EC2 copies until CloudFront and all application pages have been verified.

The attendee-card feature has been removed. Do not upload its old assets. Previously synchronized attendee-card objects may still exist in S3 from the earlier full website sync; inspect the exact keys and remove those obsolete objects in a separately approved cleanup after confirming they are not needed. Do not delete unrelated uploads.

## Validation checklist before merge/deployment

1. Run `php -l` against every changed PHP file.
2. Confirm PHP-FPM can run `aws --version` and write a disposable test object to the intended S3 prefix; remove only that known test object afterwards.
3. Confirm CloudFront returns HTTP 200 for representative existing image keys.
4. Confirm no browser image URLs point to S3 directly and no bucket ACL/public policy was introduced.
5. Test Super Admin uploads for members, events (single and multiple), badges, partners, volunteers, guests, and swags.
6. Test Events Admin multi-image galleries and editing/keeping existing photos.
7. Test member profile photo upload.
8. Test multiple 8–9 MB images in one gallery request, original byte-size preservation, and a rejected invalid file.
9. Confirm registration, check-in, attendee ID management, and all non-image features remain unchanged.
10. Keep EC2 local image copies until a rollback point has passed.

## Rollback

The current design leaves EC2 image copies in place during migration. If the S3 upload or CloudFront path is not working, revert the application branch and continue serving local images. Do not remove EC2 copies or alter the private bucket policy as part of the initial rollout.
