<?php

declare(strict_types=1);

namespace Rllngr\Doczer;

use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Content\Field;
use Kirby\Http\Response;
use Throwable;

/**
 * Lecture seule du contenu public pour doczer.
 * Rien de confidentiel ne vit dans Kirby : tout ce qui sort d'ici est déjà publiable.
 */
class Connector
{
    /**
     * Toutes les routes passent par ici : clé + adresse IP autorisée, sinon 403.
     */
    public static function guard(callable $action): Response
    {
        if (static::authorized() === false) {
            return static::json(['error' => 'Forbidden'], 403);
        }

        try {
            $result = $action();
        } catch (Throwable $e) {
            return static::json(['error' => $e->getMessage()], 500);
        }

        return $result instanceof Response ? $result : static::json($result);
    }

    /**
     * URL de doczer pour l'entrée de menu du Panel, seulement si elle est utilisable.
     */
    public static function panelUrl(): string|null
    {
        $url = trim((string) option('rllngr.kirby-doczer.url', ''));

        if ($url === '' || preg_match('!^https?://!i', $url) !== 1) {
            return null;
        }

        return rtrim($url, '/');
    }

    public static function authorized(): bool
    {
        $key      = (string) option('rllngr.kirby-doczer.key', '');
        $provided = (string) ($_SERVER['HTTP_X_DOCZER_KEY'] ?? '');

        if ($key === '' || hash_equals($key, $provided) === false) {
            return false;
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        foreach ((array) option('rllngr.kirby-doczer.allowedIps', []) as $allowed) {
            if (static::ipMatches($ip, (string) $allowed) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * `127.0.0.1`, `::1` ou un bloc IPv4 (`172.16.0.0/12`, pour un conteneur Docker)
     */
    public static function ipMatches(string $ip, string $allowed): bool
    {
        if (str_contains($allowed, '/') === false) {
            return $ip === $allowed;
        }

        [$subnet, $bits] = explode('/', $allowed, 2);
        $ipLong     = ip2long($ip);
        $subnetLong = ip2long($subnet);

        if ($ipLong === false || $subnetLong === false) {
            return false;
        }

        $mask = -1 << (32 - (int) $bits);

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }

    public static function site(): array
    {
        $site         = site();
        $presentation = static::presentation();

        return [
            'title'        => $site->title()->value(),
            'url'          => $site->url(),
            'language'     => kirby()->language()?->code(),
            'presentation' => $presentation === null ? null : [
                'id'    => $presentation->id(),
                'title' => $presentation->title()->value(),
                'html'  => static::html($presentation->content()->get((string) (option('rllngr.kirby-doczer.presentationField') ?: static::field('description')))),
                'images' => static::images($presentation, null),
            ],
            'plugin'       => ['version' => kirby()->plugin('rllngr/kirby-doczer')?->version()],
        ];
    }

    public static function projects(): array
    {
        $list = [];

        foreach (static::projectPages() as $page) {
            $list[] = static::summary($page);
        }

        return ['projects' => $list];
    }

    public static function project(string $id): array
    {
        $page = static::findProject($id);

        if ($page === null) {
            throw new \Exception('Project not found');
        }

        return static::summary($page) + [
            'html'   => static::html($page->content()->get(static::field('description'))),
            'images' => static::images($page, static::field('gallery')),
        ];
    }

    public static function findProject(string $id): Page|null
    {
        foreach (static::projectPages() as $page) {
            if ($page->id() === $id || $page->uuid()?->toString() === $id) {
                return $page;
            }
        }

        return null;
    }

    /**
     * Fichier d'un projet ou de la page de présentation, par id (`projets/villa/photo.jpg`)
     */
    public static function findFile(string $id): File|null
    {
        $pages = static::projectPages()->toArray(fn ($page) => $page);

        if (($presentation = static::presentation()) !== null) {
            $pages[] = $presentation;
        }

        foreach ($pages as $page) {
            foreach ($page->files() as $file) {
                if ($file->id() === $id || $file->uuid()?->toString() === $id) {
                    return $file;
                }
            }
        }

        return null;
    }

    protected static function projectPages(): \Kirby\Cms\Pages
    {
        $site   = site();
        $parent = $site->findPageOrDraft((string) option('rllngr.kirby-doczer.projects'));

        if ($parent === null) {
            return new \Kirby\Cms\Pages([]);
        }

        return option('rllngr.kirby-doczer.drafts', true) === true
            ? $parent->childrenAndDrafts()
            : $parent->children();
    }

    protected static function presentation(): Page|null
    {
        $id = option('rllngr.kirby-doczer.presentation');

        return is_string($id) && $id !== '' ? site()->findPageOrDraft($id) : null;
    }

    protected static function summary(Page $page): array
    {
        $cover = static::images($page, static::field('gallery'))[0] ?? null;

        return [
            'id'       => $page->id(),
            'uuid'     => $page->uuid()?->toString(),
            'title'    => $page->title()->value(),
            'status'   => $page->status(),
            'url'      => $page->isDraft() ? null : $page->url(),
            'type'     => static::text($page->content()->get(static::field('type'))),
            'tags'     => static::tags($page->content()->get(static::field('tags'))),
            'modified' => date('c', $page->modified()),
            'cover'    => $cover,
        ];
    }

    /**
     * Images d'une page : celles du champ fichiers configuré, sinon toutes, dans l'ordre du Panel
     */
    protected static function images(Page $page, string|null $field): array
    {
        $files = null;

        if ($field !== null && $page->content()->has($field) === true) {
            $files = $page->content()->get($field)->toFiles();
        }

        // une vidéo ne s'imprime pas : on prend son affiche (`clip.mp4` → `clip-poster.jpg`, comme videozer)
        $printable = [];

        foreach ($files ?? [] as $file) {
            $image = $file->type() === 'video' ? static::poster($page, $file) : $file;
            if ($image !== null && $image->type() === 'image') {
                $printable[$image->id()] = $image;
            }
        }

        if ($printable === []) {
            foreach ($page->images()->sortBy('sort', 'asc', 'filename', 'asc') as $file) {
                $printable[$file->id()] = $file;
            }
        }

        $content = rtrim((string) realpath(kirby()->root('content')), '/') . '/';
        $list    = [];

        foreach ($printable as $file) {
            $root = (string) realpath($file->root());

            $list[] = [
                'id'       => $file->id(),
                'uuid'     => $file->uuid()?->toString(),
                'filename' => $file->filename(),
                // chemin sous content/ : doczer le lit sur le disque quand il le voit
                'path'     => str_starts_with($root, $content) ? substr($root, strlen($content)) : null,
                'width'    => $file->width(),
                'height'   => $file->height(),
                'focus'    => $file->content()->get('focus')->value() ?: null,
                'alt'      => $file->content()->get('alt')->value() ?: null,
                'credit'   => $file->content()->get('credit')->value() ?: ($file->content()->get('copyright')->value() ?: null),
            ];
        }

        return $list;
    }

    protected static function poster(Page $page, File $video): File|null
    {
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $extension) {
            if ($poster = $page->file($video->name() . '-poster.' . $extension)) {
                return $poster;
            }
        }

        return null;
    }

    /**
     * Texte riche : champ blocks, sinon Markdown / KirbyText
     */
    protected static function html(Field $field): string
    {
        $value = trim((string) $field->value());

        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, '[') === true && json_decode($value) !== null) {
            return $field->toBlocks()->toHtml();
        }

        return $field->kirbytext()->value();
    }

    protected static function text(Field $field): string|null
    {
        $value = trim((string) $field->value());

        return $value === '' ? null : $value;
    }

    protected static function tags(Field $field): array
    {
        return array_values(array_filter($field->split(',')));
    }

    protected static function field(string $name): string
    {
        $fields = (array) option('rllngr.kirby-doczer.fields', []);

        return (string) ($fields[$name] ?? $name);
    }

    protected static function json(array $data, int $code = 200): Response
    {
        return Response::json($data, $code, false, ['Cache-Control' => 'no-store']);
    }
}
