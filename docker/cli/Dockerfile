FROM wordpress:cli-php8.3

# The imagick extension in this image ships without the JPEG delegate, so
# WebP Express cannot detect JPEG quality (and "auto quality" /
# "auto-limit-headroom" get disabled). The imagemagick package provides the
# coders for the extension, plus the "identify" binary used as a fallback.
USER root
RUN apk add --no-cache imagemagick

# Keep the image's original default; compose pins the service to uid 33.
USER www-data
