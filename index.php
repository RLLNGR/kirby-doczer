<?php

declare(strict_types=1);

use Kirby\Cms\App as Kirby;
use Kirby\Http\Response;
use Rllngr\Doczer\Connector;

@include_once __DIR__ . '/vendor/autoload.php';

load([
    'Rllngr\\Doczer\\Connector' => 'src/Connector.php',
], __DIR__);

/**
 * Plugin de connexion doczer : lecture seule, clé dans la config,
 * requêtes acceptées seulement depuis la machine (le VPS du client).
 *
 * config.php :
 *   'rllngr.kirby-doczer.key'          => 'clé générée à l'installation de doczer',
 *   'rllngr.kirby-doczer.projects'     => 'projets',          // page parente des projets
 *   'rllngr.kirby-doczer.presentation' => 'a-propos',         // page de présentation (optionnel)
 *   'rllngr.kirby-doczer.presentationField' => 'text',        // son champ de texte (défaut : celui de la description)
 *   'rllngr.kirby-doczer.fields'       => [                   // champs du site → champs doczer
 *       'description' => 'text',
 *       'type'        => 'typology',
 *       'tags'        => 'tags',
 *       'gallery'     => 'gallery',             // champ files ; vide = toutes les images
 *   ],
 *   'rllngr.kirby-doczer.drafts'       => true,               // brouillons visibles dans doczer
 *   'rllngr.kirby-doczer.allowedIps'   => ['127.0.0.1', '::1'],
 *   'rllngr.kirby-doczer.url'          => 'https://doczer.exemple.fr', // ouvre doczer depuis le menu du Panel
 *   'rllngr.kirby-doczer.label'        => 'Dossiers',          // libellé de l'entrée (défaut : doczer)
 */
Kirby::plugin('rllngr/kirby-doczer', [
    'options' => [
        'key'          => null,
        'projects'     => 'projets',
        'presentation' => null,
        'presentationField' => null,
        'fields'       => [
            'description' => 'text',
            'type'        => 'typology',
            'tags'        => 'tags',
            'gallery'     => 'gallery',
        ],
        'drafts'       => true,
        'allowedIps'   => ['127.0.0.1', '::1'],
        'url'          => null,
        'label'        => 'doczer',
    ],

    // Entrée dans le menu latéral du Panel : ouvre doczer dans un nouvel onglet.
    // Pas d'URL configurée, pas d'entrée — rien à ouvrir.
    'areas' => [
        'doczer' => fn () => [
            'label'  => (string) option('rllngr.kirby-doczer.label', 'doczer'),
            'icon'   => 'book',
            'menu'   => fn () => Connector::panelUrl() !== null,
            'link'   => Connector::panelUrl() ?? '',
            'target' => '_blank',
        ],
    ],

    'routes' => [
        [
            'pattern' => 'doczer/api/site',
            'action'  => fn () => Connector::guard(fn () => Connector::site()),
        ],
        [
            'pattern' => 'doczer/api/projects',
            'action'  => fn () => Connector::guard(fn () => Connector::projects()),
        ],
        [
            'pattern' => 'doczer/api/projects/(:all)',
            'action'  => fn (string $id) => Connector::guard(fn () => Connector::project($id)),
        ],
        [
            // original d'un fichier, pour un doczer qui ne voit pas le dossier content sur le disque
            'pattern' => 'doczer/api/file',
            'action'  => function () {
                return Connector::guard(function () {
                    $file = Connector::findFile((string) get('id'));

                    if ($file === null) {
                        return Response::json(['error' => 'File not found'], 404);
                    }

                    return Response::file($file->root());
                });
            },
        ],
    ],
], info: [
    'version' => '0.1.0',
]);
