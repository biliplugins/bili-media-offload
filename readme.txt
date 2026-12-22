=== Bili Plugins Media Offload ===
Contributors: biliplugins
Tags: amazon s3, cloudflare r2, offload media, cloud storage, media library
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Offload media to Amazon S3 or Cloudflare R2, serve it from there, and bring your files back any time.

== Description ==

**Bili Plugins Media Offload** copies your Media Library to your own Amazon S3 or Cloudflare R2 bucket and loads images from there on your site.

**Features:**

* Offloads new uploads automatically, with every image size.
* Offloads your existing library in the background.
* Serves images, `srcset` and links from the bucket, and updates the URLs in your posts.
* Choose or create a bucket from the settings page.
* Cloudflare R2 needs only an API token. Files load from your custom domain or the r2.dev URL.
* Can delete the local copies to free up space, and download them again.
* Can delete the offloaded files and point your posts back at your own server.
* Lets you change provider: files are brought back before the new one is used.
* WP-CLI commands: `wp bili-offload offload`, `restore-offloaded`, `delete-offloaded`, `delete-local` and `config`.

You need your own Amazon Web Services or Cloudflare account. Their charges apply.

= Before you deactivate or delete this plugin =

Offloaded media loads from your bucket only while this plugin is active, and your posts contain the bucket's URLs. First run **Delete Offloaded Files** in **Media → Media Offload**. It downloads any missing files, points your posts back at your own server, and then deletes the copies in the bucket.

**Download Files to Server** only brings the files back. It does not change the URLs in your posts.

= Using Media Library Manager? =

This plugin does not import data from Media Library Manager. Media that it has offloaded must be brought back to your server **before** you switch: run its Delete Offloaded Files tool, then deactivate it. Otherwise this plugin won't know where those files are. While Media Library Manager is active, this plugin only shows a notice and does nothing else.

== External services ==

This plugin connects to a cloud storage service that you choose. Nothing is contacted until you enter credentials for a service or set them in `wp-config.php`, and only the service you set up is used.

= Amazon S3 =

Used to store and serve your media when you choose Amazon S3.

* When you connect or open the settings page: requests signed with your AWS access key, to check the connection, list buckets, create a bucket if you ask for one, and check that the bucket can be read publicly.
* When media is uploaded or you run a bulk tool: your media files with their names, folders and file types, plus requests to check, download or delete those files.
* When someone visits your site: their browser loads offloaded images directly from Amazon S3, which receives their IP address and browser details.

This service is provided by Amazon Web Services: [service terms](https://aws.amazon.com/service-terms/), [customer agreement](https://aws.amazon.com/agreement/), [privacy notice](https://aws.amazon.com/privacy/).

= Cloudflare (REST API and R2) =

Used to store and serve your media when you choose Cloudflare R2.

* Cloudflare REST API (`api.cloudflare.com`), only when you connect a token, choose a bucket or turn on its r2.dev URL: your API token, account ID and bucket name, to find your account and the bucket's public address.
* R2 storage (`r2.cloudflarestorage.com`), when you connect, list or create buckets, upload media, or run a bulk tool: signed requests with your media files, their names, folders and file types. A small text file is uploaded and deleted once to check that the public address works.
* When someone visits your site: their browser loads offloaded images from your bucket's public address, served by Cloudflare, which receives their IP address and browser details.

This service is provided by Cloudflare: [terms](https://www.cloudflare.com/terms/), [developer platform terms](https://www.cloudflare.com/service-specific-terms-developer-platform/), [privacy policy](https://www.cloudflare.com/privacypolicy/).

== Installation ==

1. In WordPress, go to **Plugins → Add New Plugin**, search for "Bili Plugins Media Offload", then install and activate it.
2. Go to **Media → Media Offload** and turn on offloading.
3. Choose Amazon S3 or Cloudflare R2 and enter your credentials.
4. Choose or create a bucket. It must be publicly readable for images to load.
5. Click **Offload Media** to offload your existing library.

= Credentials in wp-config.php =

To keep credentials out of the database, define them in `wp-config.php`:

* Amazon S3: `BILIMO_AWS_ACCESS_KEY_ID` and `BILIMO_AWS_SECRET_ACCESS_KEY`
* Cloudflare R2: `BILIMO_R2_API_TOKEN`

== Frequently Asked Questions ==

= Are my local files deleted? =

Not unless you run **Delete Local Files**. It refuses to run when the bucket can't be read publicly.

= Where are my credentials stored? =

In your site's database, as plain text, unless you set them in `wp-config.php`. They are never sent to the browser. Use a key or token that can only access storage.

= Why are my images not loading from the bucket? =

The bucket must be publicly readable. The settings page checks this and links to the setting to change. New Amazon S3 buckets are private.

= What happens when I change the bucket? =

Media keeps loading from the old bucket until you run Offload Media, which copies it to the new one. Files in the old bucket are not deleted.

= What happens when I delete the plugin? =

Its settings, credentials and waiting tasks are removed. No media files are deleted, on your server or in the cloud. For media still in the cloud, the record of where it is stored is kept, so reinstalling the plugin can find it. Read "Before you deactivate or delete this plugin" first.

== Source code and building ==

The admin screen is built from the files in `admin-ui/`, which are included in this plugin with the build configuration and lock files. The built files are in `assets/`. `assets/admin.js` is written by hand and is not built.

To build it yourself you need Node.js 20 or later, pnpm and Composer. In the plugin folder, run:

1. `pnpm install`
2. `composer install --no-dev`
3. `pnpm run build`

The built files are copied to `assets/`. The admin screen uses React Hook Form, TanStack Query, React Hot Toast and React Icons (all MIT licensed or GPL compatible). Background jobs use [Action Scheduler](https://actionscheduler.org/) (GPLv3 or later), in `vendor/`.

== Changelog ==

= 1.0.0 =

* First release.
