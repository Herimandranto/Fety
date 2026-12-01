<?php

declare(strict_types=1);

namespace App\Story;

use App\Entity\User;
use App\Enum\EventCategory;
use App\Factory\EventFactory;
use App\Factory\PromoCodeFactory;
use App\Factory\TicketTypeFactory;
use App\Factory\UserFactory;
use App\Factory\VenueFactory;
use Zenstruck\Foundry\Story;

/**
 * Realistic demo dataset for the portfolio demo and local development.
 * Every account uses the password DemoStory::PASSWORD.
 */
final class DemoStory extends Story
{
    public const string PASSWORD = 'demo1234';

    /**
     * Cover photos by event title: images.unsplash.com photo ids (Unsplash License, free to use).
     */
    private const array COVERS = [
        'Nuit Salegy & Afro-House' => '1540039155733-5bb30b53aa14',
        'Festival des Lumières Électro' => '1577648674937-f3851cfbfad8',
        'Stand-up : Rire en Pentes' => '1607805074620-5802aee47bdb',
        'Conférence Symfony & API Platform' => '1587825140708-dfaf72ae4b04',
        'Atelier Photo Vieux-Port' => '1554080353-321e452ccf19',
        'Gala de boxe des Docks' => '1509563268479-0f004cf3f58b',
        'Jazz au Hangar' => '1415201364774-f6f0bb35f28f',
        'Soirée découverte — entrée libre' => '1759338449452-c69d98ea7177',
        'Tournée d\'été (brouillon)' => '1468359601543-843bfaef291a',
        'Concert plein air annulé' => '1514525253161-7a46d19cd819',
        'Salon du jeu vidéo (édition passée)' => '1558008258-7ff8888b42b0',
    ];

    public function build(): void
    {
        $admin = UserFactory::new()->admin()->create([
            'email' => 'admin@fety.test', 'firstName' => 'Alice', 'lastName' => 'Admin', 'password' => self::PASSWORD,
        ]);
        $this->addState('admin', $admin);

        $productions = UserFactory::new()->organizer('Fety Productions')->create([
            'email' => 'orga@fety.test', 'firstName' => 'Hery', 'lastName' => 'Rakoto', 'password' => self::PASSWORD,
        ]);
        $lumiere = UserFactory::new()->organizer('Lumière Live')->create([
            'email' => 'orga2@fety.test', 'firstName' => 'Claire', 'lastName' => 'Martin', 'password' => self::PASSWORD,
        ]);
        $this->addState('organizer', $productions);

        $customer = UserFactory::createOne([
            'email' => 'client@fety.test', 'firstName' => 'Lova', 'lastName' => 'Rasoa', 'password' => self::PASSWORD,
        ]);
        $this->addState('customer', $customer);
        UserFactory::createMany(8);

        $venues = [
            'arena' => VenueFactory::createOne(['name' => 'Arena Seine', 'address' => '12 quai de la Gare', 'city' => 'Paris', 'capacity' => 6000, 'latitude' => 48.835800, 'longitude' => 2.377800, 'createdBy' => $productions]),
            'cabaret' => VenueFactory::createOne(['name' => 'Le Cabaret des Pentes', 'address' => '5 montée de la Grande-Côte', 'city' => 'Lyon', 'capacity' => 350, 'latitude' => 45.770600, 'longitude' => 4.831500, 'createdBy' => $productions]),
            'docks' => VenueFactory::createOne(['name' => 'Les Docks du Sud', 'address' => '40 boulevard des Dames', 'city' => 'Marseille', 'capacity' => 2500, 'latitude' => 43.307000, 'longitude' => 5.366500, 'createdBy' => $lumiere]),
            'hangar' => VenueFactory::createOne(['name' => 'Hangar 14', 'address' => 'Quai des Chartrons', 'city' => 'Bordeaux', 'capacity' => 1200, 'latitude' => 44.856700, 'longitude' => -0.566000, 'createdBy' => $lumiere]),
            'tana' => VenueFactory::createOne(['name' => 'Esplanade d\'Anosy', 'address' => 'Lac Anosy', 'city' => 'Antananarivo', 'country' => 'MG', 'capacity' => 4000, 'latitude' => -18.917000, 'longitude' => 47.524000, 'createdBy' => $productions]),
        ];

        $events = [
            ['Nuit Salegy & Afro-House', EventCategory::Concert, 'tana', $productions, 21, ['Pelouse' => [1500, 2500], 'Carré Or' => [4500, 300]]],
            ['Festival des Lumières Électro', EventCategory::Festival, 'arena', $productions, 35, ['Pass 1 jour' => [4900, 2500], 'Pass 2 jours' => [8500, 1500], 'VIP Backstage' => [19000, 150]]],
            ['Stand-up : Rire en Pentes', EventCategory::Theatre, 'cabaret', $productions, 9, ['Placement libre' => [2200, 300]]],
            ['Conférence Symfony & API Platform', EventCategory::Conference, 'hangar', $lumiere, 48, ['Early bird' => [9900, 200], 'Standard' => [14900, 600], 'Étudiant' => [2900, 100]]],
            ['Atelier Photo Vieux-Port', EventCategory::Workshop, 'docks', $lumiere, 14, ['Atelier' => [6500, 25]]],
            ['Gala de boxe des Docks', EventCategory::Sport, 'docks', $lumiere, 60, ['Gradins' => [3000, 1800], 'Ring side' => [12000, 120]]],
            ['Jazz au Hangar', EventCategory::Concert, 'hangar', $lumiere, 4, ['Assis' => [2800, 400], 'Debout' => [1800, 600]]],
            ['Soirée découverte — entrée libre', EventCategory::Other, 'cabaret', $productions, 12, ['Gratuit' => [0, 150]]],
        ];

        foreach ($events as [$title, $category, $venueKey, $organizer, $inDays, $ticketTypes]) {
            $venue = $venues[$venueKey];
            $event = EventFactory::new()->published()->startingIn($inDays, 5)->create([
                'title' => $title,
                'category' => $category,
                'venue' => $venue,
                'organizer' => $organizer,
                'description' => $this->describe($title, $venue->getCity()),
                'timezone' => 'MG' === $venue->getCountry() ? 'Indian/Antananarivo' : 'Europe/Paris',
                'coverImageUrl' => self::cover($title),
            ]);

            $position = 0;
            foreach ($ticketTypes as $name => [$price, $quota]) {
                TicketTypeFactory::createOne(['event' => $event, 'name' => $name, 'priceCents' => $price, 'quota' => $quota, 'position' => $position++]);
            }
        }

        // A draft (visible only to its organizer), a cancelled and a past event.
        $draft = EventFactory::new()->startingIn(90)->create(['title' => 'Tournée d\'été (brouillon)', 'coverImageUrl' => self::cover('Tournée d\'été (brouillon)'), 'venue' => $venues['arena'], 'organizer' => $productions, 'category' => EventCategory::Concert]);
        TicketTypeFactory::createOne(['event' => $draft, 'name' => 'Standard', 'priceCents' => 3500, 'quota' => 3000]);

        $cancelled = EventFactory::new()->cancelled('Intempéries annoncées')->startingIn(20)->create(['title' => 'Concert plein air annulé', 'coverImageUrl' => self::cover('Concert plein air annulé'), 'venue' => $venues['docks'], 'organizer' => $lumiere, 'category' => EventCategory::Concert]);
        TicketTypeFactory::createOne(['event' => $cancelled, 'name' => 'Standard', 'priceCents' => 2500, 'quota' => 800]);

        $past = EventFactory::new()->published()->startingIn(-15)->create(['title' => 'Salon du jeu vidéo (édition passée)', 'coverImageUrl' => self::cover('Salon du jeu vidéo (édition passée)'), 'venue' => $venues['hangar'], 'organizer' => $lumiere, 'category' => EventCategory::Other]);
        TicketTypeFactory::createOne(['event' => $past, 'name' => 'Entrée', 'priceCents' => 1200, 'quota' => 1000]);

        PromoCodeFactory::createOne(['event' => EventFactory::find(['title' => 'Conférence Symfony & API Platform']), 'code' => 'SYMFONY20', 'percentOff' => 20, 'maxUses' => 50]);
        PromoCodeFactory::createOne(['event' => EventFactory::find(['title' => 'Festival des Lumières Électro']), 'code' => 'LUMIERES10', 'percentOff' => 10]);
    }

    public static function organizer(): User
    {
        /** @var User */
        return self::get('organizer');
    }

    public static function customer(): User
    {
        /** @var User */
        return self::get('customer');
    }

    private static function cover(string $title): string
    {
        return 'https://images.unsplash.com/photo-'.self::COVERS[$title].'?auto=format&fit=crop&w=1600&h=900&q=80';
    }

    private function describe(string $title, string $city): string
    {
        return <<<TXT
            {$title} — à {$city}.

            Une soirée pensée pour le public : programmation soignée, son et lumière professionnels, bar et restauration sur place.
            Les billets sont nominatifs et envoyés par e-mail au format PDF avec un QR code à présenter à l'entrée.

            Ouverture des portes 1 h avant le début. Accès PMR, vestiaire disponible.
            TXT;
    }
}
