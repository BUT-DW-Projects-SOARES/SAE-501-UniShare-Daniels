<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use App\Repository\TrajetRepository;

/** Un aller-retour regroupe deux trajets pour permettre de réserver ou d'annuler chaque sens séparément. */
#[ORM\Entity(repositoryClass: TrajetRepository::class)]
#[ORM\Table(name: 'trajet')]
#[ORM\Index(name: 'ix_trajet_groupe_aller_retour', columns: ['groupe_aller_retour'])]
#[ORM\Index(name: 'fk_trajet_conducteur_id', columns: ['conducteur_id'])]
#[ORM\Index(name: 'ix_trajet_date_sens_statut', columns: ['date_locale', 'sens', 'statut'])]
#[ORM\Index(name: 'fk_trajet_auteur_note', columns: ['auteur_note_id'])]
class Trajet
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'id', type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'conducteur_id', referencedColumnName: 'id', nullable: false)]
    private ?Utilisateur $conducteur = null;

    #[ORM\Column(name: 'date_locale', type: 'date_immutable')]
    private \DateTimeImmutable $dateLocale;

    #[ORM\Column(name: 'sens', type: 'string', length: 10)]
    private string $sens = '';

    #[ORM\Column(name: 'heure_depart', type: 'time_immutable')]
    private \DateTimeImmutable $heureDepart;

    #[ORM\Column(name: 'capacite', type: 'smallint')]
    private int $capacite = 0;

    #[ORM\Column(name: 'statut', type: 'string', length: 20)]
    private string $statut = '';

    #[ORM\Column(name: 'groupe_aller_retour', type: 'string', length: 32, nullable: true)]
    private ?string $groupeAllerRetour = null;

    #[ORM\Column(name: 'note', type: 'string', length: 300, nullable: true)]
    private ?string $note = null;

    // Le passager qui crée le covoiturage peut être l'auteur de la note.
    #[ORM\ManyToOne(targetEntity: Utilisateur::class)]
    #[ORM\JoinColumn(name: 'auteur_note_id', referencedColumnName: 'id', nullable: true)]
    private ?Utilisateur $auteurNote = null;

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): self
    {
        $this->note = $note;

        return $this;
    }

    public function getGroupeAllerRetour(): ?string
    {
        return $this->groupeAllerRetour;
    }

    public function setGroupeAllerRetour(?string $value): self
    {
        $this->groupeAllerRetour = $value;

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getConducteur(): ?Utilisateur
    {
        return $this->conducteur;
    }

    public function setConducteur(?Utilisateur $value): self
    {
        $this->conducteur = $value;

        return $this;
    }

    public function getDateLocale(): \DateTimeImmutable
    {
        return $this->dateLocale;
    }

    public function setDateLocale(\DateTimeImmutable $value): self
    {
        $this->dateLocale = $value;

        return $this;
    }

    public function getSens(): string
    {
        return $this->sens;
    }

    public function setSens(string $value): self
    {
        $this->sens = $value;

        return $this;
    }

    public function getHeureDepart(): \DateTimeImmutable
    {
        return $this->heureDepart;
    }

    public function setHeureDepart(\DateTimeImmutable $value): self
    {
        $this->heureDepart = $value;

        return $this;
    }

    public function getCapacite(): int
    {
        return $this->capacite;
    }

    public function setCapacite(int $value): self
    {
        $this->capacite = $value;

        return $this;
    }

    public function getStatut(): string
    {
        return $this->statut;
    }

    public function setStatut(string $value): self
    {
        $this->statut = $value;

        return $this;
    }
}
