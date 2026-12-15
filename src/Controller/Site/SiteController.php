<?php

namespace App\Controller\Site;

use App\Service\Common\PageView;
use Normalizer;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** La recherche porte sur les pages publiques, sans exposer les données de covoiturage. */
final class SiteController
{
    public function __construct(private readonly PageView $view, private readonly Security $security) {}

    #[Route('/aide', name: 'unishare_help', defaults: ['template' => 'site/help'], methods: ['GET'])]
    #[Route('/plan-du-site', name: 'unishare_sitemap', defaults: ['template' => 'site/sitemap'], methods: ['GET'])]
    #[Route('/mentions-legales', name: 'unishare_legal', defaults: ['template' => 'site/legal'], methods: ['GET'])]
    #[Route('/credits', name: 'unishare_credits', defaults: ['template' => 'site/credits'], methods: ['GET'])]
    public function page(Request $request, string $template): Response
    {
        return $this->view->render($request, $template);
    }

    #[Route('/recherche', name: 'unishare_search', methods: ['GET'])]
    public function search(Request $request): Response
    {
        $query = trim(mb_substr($request->query->getString('q'), 0, 100));
        $terms = preg_split('/[^a-z0-9]+/', $this->normalize($query), -1, PREG_SPLIT_NO_EMPTY);
        $pages = [
            [
                'route' => 'unishare_home',
                'title' => 'Accueil',
                'description' => 'Le covoiturage entre Rotonde P+R et l’IUT de Haguenau.',
            ],
            [
                'route' => 'unishare_help',
                'title' => 'Aide',
                'description' =>
                    'Points de rendez-vous, export iCal ADE, compatibilité et annulation d’une réservation.',
            ],
            [
                'route' => 'unishare_sitemap',
                'title' => 'Plan du site',
                'description' => 'Toutes les rubriques d’UniShare.',
            ],
            [
                'route' => 'unishare_legal',
                'title' => 'Mentions légales',
                'description' => 'Informations sur le projet, les données et les contacts.',
            ],
            [
                'route' => 'unishare_credits',
                'title' => 'Crédits',
                'description' => 'L’équipe du projet et l’identité graphique Unistra.',
            ],
        ];

        if ($this->security->getUser() !== null) {
            array_push(
                $pages,
                [
                    'route' => 'unishare_calendar',
                    'title' => 'Calendrier',
                    'description' => 'Présences, horaires, compatibilité, covoiturages et places disponibles.',
                ],
                [
                    'route' => 'unishare_notifications',
                    'title' => 'Notifications',
                    'description' => 'Messages personnels, inscriptions et annulations de covoiturages.',
                ],
                [
                    'route' => 'unishare_trips',
                    'title' => 'Mes trajets',
                    'description' => 'Réservations, propositions et historique des trajets.',
                ],
                [
                    'route' => 'unishare_account',
                    'title' => 'Mon compte',
                    'description' => 'Profil enseignant, import du planning par ID utilisateur ADE et notifications.',
                ],
            );
        } else {
            $pages[] = [
                'route' => 'unishare_register',
                'title' => 'Inscription',
                'description' => 'Créer un compte enseignant et confirmer son adresse e-mail.',
            ];
            $pages[] = [
                'route' => 'unishare_password_forgotten',
                'title' => 'Mot de passe oublié',
                'description' => 'Recevoir un lien pour réinitialiser son mot de passe.',
            ];
            $pages[] = [
                'route' => 'unishare_login',
                'title' => 'Connexion',
                'description' => 'Se connecter à son compte UniShare.',
            ];
        }

        $results = $terms
            ? array_filter($pages, function (array $page) use ($terms): bool {
                $text = $this->normalize($page['title'] . ' ' . $page['description']);
                foreach ($terms as $term) {
                    if (!str_contains($text, $term)) {
                        return false;
                    }
                }

                return true;
            })
            : [];

        return $this->view->render($request, 'site/search', ['query' => $query, 'results' => $results]);
    }

    private function normalize(string $value): string
    {
        $decomposed = Normalizer::normalize($value, Normalizer::FORM_D) ?: $value;

        return mb_strtolower(preg_replace('/\p{Mn}/u', '', $decomposed) ?? $value);
    }
}
