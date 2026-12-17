<?php

/*
|--------------------------------------------------------------------------
| Journal des modifications de la politique de confidentialité (/legal/privacy)
|--------------------------------------------------------------------------
|
| SOURCE UNIQUE (aucune copie dans admin). Lu par
| App\Support\PolicyChangelog, envoyé par `php artisan policy:notify <id>` — commande lancée À LA
| MAIN par Greg, jamais planifiée (brief-politique-promesses §4.3).
|
| Une entrée par modification du texte, clé = identifiant stable (jamais réutilisé) :
|
|   'AAAA-MM-JJ-sujet' => [
|       'date'        => 'AAAA-MM-JJ',     // mise en ligne du texte modifié
|       'summary'     => ['fr' => '…', 'en' => '…'],   // ce qui change, une ou deux phrases
|       'substantial' => true,             // décision humaine, à chaque fois — jamais déduite d'un diff
|       'decided_by'  => 'Greg',           // qui a tranché « substantielle ou non »
|   ],
|
| ⚠️ N'ajouter une entrée substantielle qu'une fois le texte EN LIGNE : l'email renvoie à la page.
| Une entrée non substantielle s'écrit aussi (trace de la décision) : la commande refuse de l'envoyer.
*/

return [
    // Premier envoi réel du mécanisme §10 (brief politique-promesses §4.4) : en ligne par front #79.
    '2026-10-04-comptes-inactifs' => [
        'date' => '2026-10-04',
        'summary' => [
            'fr' => "Un compte inactif est désormais supprimé après 1 an sans connexion (au lieu de 2 ans), toujours après un email de préavis. Nouvelle règle : un compte dont l'adresse email n'est pas confirmée est supprimé au bout de 30 jours, et au plus tôt une semaine après un rappel envoyé à cette adresse.",
            'en' => 'An inactive account is now deleted after 1 year without login (instead of 2 years), still following a notice email. New rule: an account whose email address is not confirmed is deleted after 30 days, and no sooner than one week after a reminder sent to that address.',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Registre des mines (front #84 et #85, en ligne le 08/10/2026) — une entrée propre à cette
    // modification (Greg, 07/10 : une entrée par PR de politique, jamais fusionnées).
    '2026-10-08-registre-des-mines' => [
        'date' => '2026-10-08',
        'summary' => [
            'fr' => "La politique de confidentialité décrit désormais le Registre des mines, qui ouvrira bientôt : ce qu'il conserve quand un commissaire aux mines ou un bailli y enregistre un relevé, sans limite de durée, qui peut le consulter (ces deux titulaires et le dirigeant de la province), et ce qui se passe si vous supprimez votre compte : le relevé reste, mais le lien avec votre compte est supprimé.",
            'en' => "The privacy policy now describes the Mine Registry, which will open soon: what it stores when a Mines Superintendent or Sheriff saves a report to it, with no time limit, who can read it (those two office-holders and the province's leader), and what happens if you delete your account: the report remains, but its link to your account is removed.",
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Page « Vos données, outil par outil » (front #90, en ligne le 11/10/2026) — une entrée propre à
    // cette modification (Greg, 07/10 : une par PR de politique). Résumé validé par Greg tel quel.
    '2026-10-11-vos-donnees' => [
        'date' => '2026-10-11',
        'summary' => [
            'fr' => "Nouvelle page « Vos données, outil par outil » : pour chaque outil de l'Office, elle explique à quoi il sert, qui peut l'utiliser (sans compte, avec un compte, ou avec un poste validé) et ce que vous y mettez. La politique de confidentialité y renvoie désormais, outil par outil ; ses règles ne changent pas.",
            'en' => 'New page "Your data, tool by tool": for each Office tool, it explains what it is for, who can use it (no account, an account, or a validated office) and what you put into it. The privacy policy now links to it, tool by tool; its rules do not change.',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Le commissaire au commerce consulte le Registre des mines (front #91, en ligne le 16/10/2026, back #64 en ligne le
    // 15/10) — une entrée propre à cette modification (Greg, 07/10 : une par PR de politique). « Substantielle » :
    // décision de Greg, 16/10/2026 (elle ajoute un destinataire à la liste de ceux qui lisent le registre, §6).
    '2026-10-16-commerce-lit-registre' => [
        'date' => '2026-10-16',
        'summary' => [
            'fr' => "Le commissaire au commerce d'une province peut désormais consulter le Registre des mines de cette province, en lecture seule, comme son dirigeant : il rejoint la liste de ceux qui y ont accès (article 6 de la politique de confidentialité). L'écriture reste réservée au commissaire aux mines et au bailli. Rien d'autre ne change.",
            'en' => "A province's Trade Minister may now read that province's Mine Registry, read-only, like its leader: they join the list of people who have access to it (section 6 of the privacy policy). Writing stays reserved for the Mines Superintendent and the Sheriff. Nothing else changes.",
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Prix des mines de la province (front #94, en ligne le 16/10/2026 ; les prix eux-mêmes, back #63, en ligne le 15/10) — une
    // entrée propre à cette modification (Greg, 07/10 : une par PR de politique). « Substantielle » : décision de Greg, 16/10/2026
    // (donnée nouvelle liée à un compte, destinataire nouveau — l'email quotidien —, durée sans limite). Texte :
    '2026-10-16-prix-des-mines' => [
        'date' => '2026-10-16',
        'summary' => [
            'fr' => "Les prix des mines d'une province sont désormais tenus par le commissaire au commerce, le commissaire aux mines et le bailli : l'Office conserve ces prix sans limite de durée, avec le personnage qui les a saisis ou corrigés. Les autres titulaires de ces postes reçoivent un résumé quotidien des changements. Si votre compte est supprimé, les prix restent, sans lien avec vous.",
            'en' => 'A province\'s mine prices are now kept by the Trade Minister, the Mines Superintendent and the Sheriff: the Office keeps these prices with no time limit, along with the character who recorded or corrected them. The other holders of these offices receive a daily summary of changes. If your account is deleted, the prices stay, with no link to you.',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Décode le code, activité du module Animation (back #72, front #101 — à dater de leur mise en ligne) — une entrée propre à
    // cette modification. « Substantielle » : décision de Greg, 28/10/2026 (données nouvelles : mot de passe hors compte, email
    // facultatif, empreinte d'IP en mode public ; l'activité privée disparaît avec le personnage ou le compte). Texte :
    // Ne s'envoie (`policy:notify`) qu'une fois le texte EN LIGNE.
    '2026-10-28-decode-le-code' => [
        'date' => '2026-10-28',
        'summary' => [
            'fr' => "Une nouvelle activité, « Décode le code », ouvre dans la Salle des Jeux. Jouée avec votre personnage, elle disparaît avec lui ou avec votre compte. Jouée sans compte, l'Office conserve un pseudo, un mot de passe haché, une adresse email facultative et une empreinte à sens unique de la connexion, effacés à la clôture ; la page de résumé reste visible 5 ans, sans les propositions reçues (articles 3, 5 et 6 de la politique de confidentialité, et article 3 de la politique des cookies).",
            'en' => 'A new activity, “Crack the Code”, opens in the Games Hall. Played with your character, it disappears with it or with your account. Played without an account, the Office keeps a nickname, a hashed password, an optional email address and a one-way fingerprint of the connection, erased when the activity closes; the summary page stays visible for 5 years, without the proposals received (sections 3, 5 and 6 of the privacy policy, and section 3 of the cookie policy).',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Grille des lots, 2ᵉ activité du module Animation, et réécriture du texte d'Animation en UN chapitre commun avec Décode le
    // code (back et front de `feat/rewards-grid` — à dater de leur mise en ligne ; la date ci-dessous est provisoire). Une entrée
    // propre à cette modification. « Substantielle » : nouveau traitement (la Grille des lots : données du mode sans compte
    // identiques à celles de Décode le code, lots et noms de personnages conservés 5 ans après la clôture) et réécriture du
    // chapitre en un texte unique — sans mention d'un changement de la clôture à 30 jours (Cowork et Greg, 11/11/2026 : le
    // texte en ligne la décrivait déjà pour les deux modes).
    // Ne s'envoie (`policy:notify`) qu'une fois le texte EN LIGNE ; le type `rewards`
    // ne s'active (bouton de /anim) qu'après.
    '2026-11-11-animation-grille-des-lots' => [
        'date' => '2026-11-11',
        'summary' => [
            'fr' => "Une deuxième activité, la « Grille des lots », rejoint « Décode le code » dans la Salle des Jeux, et la politique de confidentialité décrit désormais les deux dans un seul chapitre « Animation ». Jouée avec votre personnage, une activité disparaît avec lui ou avec votre compte. Jouée sans compte, l'Office conserve un pseudo, un mot de passe haché, une adresse email facultative et une empreinte à sens unique de la connexion, effacés à la clôture ; la page de résumé reste visible 5 ans — pour la Grille des lots, avec ses lots et les noms des personnages qui ont choisi une case (articles 3, 5 et 6 de la politique de confidentialité, article 3 de la politique des cookies, et page « Vos données »).",
            'en' => 'A second activity, the “Prize Grid”, joins “Crack the Code” in the Games Hall, and the privacy policy now describes both in a single “Animation” chapter. Played with your character, an activity disappears with it or with your account. Played without an account, the Office keeps a nickname, a hashed password, an optional email address and a one-way fingerprint of the connection, erased when the activity closes; the summary page stays visible for 5 years — for the Prize Grid, with its prizes and the names of the characters who chose a cell (sections 3, 5 and 6 of the privacy policy, section 3 of the cookie policy, and the “Your data” page).',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Gestion des stocks — inventaires (back #83 et front #111 mergées le 11/11/2026 ; le texte de la politique, de « Vos données » et
    // des cookies part avec `feat/inventory-legal` — à dater de sa mise en ligne, la date ci-dessous est provisoire). Une entrée propre à
    // cette modification. « Substantielle » : nouveau traitement (réglages et texte des inventaires collés enregistrés pour un compte,
    // chiffrés ; historique de la province) et nouveaux destinataires (le maire lit l'inventaire de sa ville, le commissaire au commerce
    // et le dirigeant celui de leur province). Texte validé par Greg le
    // 11/11/2026. Ne s'envoie (`policy:notify`) qu'une fois le texte EN LIGNE.
    '2026-11-11-gestion-des-stocks' => [
        'date' => '2026-11-11',
        'summary' => [
            'fr' => "Un nouveau chapitre, la « Gestion des stocks », décrit désormais ce que l'Office conserve de vos inventaires. Avec un compte, vos réglages d'inventaire et le texte de vos inventaires collés sont enregistrés en base de données (le texte est chiffré), afin que vous les retrouviez d'un appareil à l'autre ; sans compte, ils restent dans votre navigateur. L'inventaire d'une ville est lisible du maire en fonction, celui d'une province du commissaire au commerce et du dirigeant, et la province en conserve l'historique. Consultez la politique de confidentialité mise à jour pour le détail.",
            'en' => 'A new chapter, “Stock Management”, now describes what the Office keeps of your inventories. With an account, your inventory settings and the text of your pasted inventories are stored in the database (the text is encrypted) so that you can find them again from one device to another; without an account, they stay in your browser. A city’s inventory can be read by its acting mayor, a province’s by its Trade Minister and its leader, and the province keeps its history. See the updated privacy policy for details.',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Registre des stocks (20/11/2026, PR 0 du -registre-et-reorganisation-sdc ; écriture ouverte par la PR 2). Une entrée propre à cette modification. « Substantielle » :
    // nouveau traitement (l'inventaire d'une ville s'ajoute à l'historique de la province : instantanés datés conservés et transmis au
    // successeur du poste) et pseudo du rédacteur remplacé visible. Pas de nouveau destinataire (le maire lit sa ville, le commissaire
    // au commerce et le dirigeant leur province) ; rien pour l'inventaire personnel (reporté) ni pour le bailli (Q2 : n'écrit pas).
    // ⚠️ `date` PROVISOIRE : à dater de la mise en ligne du texte. Ne s'envoie (`policy:notify`) qu'une fois le texte EN LIGNE, et à
    // confirmer par Greg (`decided_by`).
    '2026-11-20-registre-des-stocks' => [
        'date' => '2026-11-20',
        'summary' => [
            'fr' => "Registre des stocks — L'Office conserve désormais un historique daté de vos inventaires municipaux et comtaux, enregistrés à votre initiative dans le Registre des stocks. Si un inventaire est remplacé par un autre officier, le pseudo du rédacteur précédent reste visible dans l'historique, afin de garantir la traçabilité des données du poste. Rien ne change pour votre inventaire personnel, ni pour les personnes qui peuvent lire ces inventaires (voir §6).",
            'en' => 'Stock Registry — The Office now keeps a dated history of your city and county inventories, saved at your initiative in the Stock Registry. If an inventory is replaced by another officer, the previous author’s character name remains visible in the history, to ensure traceability of office data. Nothing changes for your personal inventory, or for the people who can read these inventories (see §6).',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // La Salle des gardes (module Sécurité, validé le 22/11/2026, PR 3-0 : front #148 et back #105, en ligne le 22/11/2026). Une entrée propre à cette modification. Le module n'écrit encore rien (écriture ouverte par la PR 3-1) :
    // l'email dit « conservera quand ce module ouvrira ».
    '2026-11-22-salle-des-gardes' => [
        'date' => '2026-11-22',
        'summary' => [
            'fr' => "Un nouveau chapitre, la « Salle des gardes », décrit désormais ce que l'Office conservera quand ce module ouvrira. Les titulaires habilités d'une province — le prévôt, le connétable, le capitaine, le maire et les douaniers validés, et en lecture seule le procureur et le dirigeant — pourront y saisir des bilans de défense de leur ville et tenir des listes rouge et verte de pseudos de personnages, avec le texte copié depuis le jeu. Les bilans sont chiffrés, lisibles de ces seuls titulaires, conservés sans limite de durée, et ne figurent pas dans l'export de vos données ; les pseudos cités ne sont liés à aucun compte. Si votre personnage demande à devenir douanier, l'Office conserve aussi ce statut, supprimé avec votre personnage. Consultez la politique de confidentialité mise à jour pour le détail (articles 3 à 7 et page « Vos données »).",
            'en' => 'A new chapter, the “Guardroom”, now describes what the Office will keep once this module opens. A province’s authorised office-holders — the Constable, the Sergeant, the Captain, the mayor and validated customs officers, and, read-only, the Public Prosecutor and the leader — will be able to enter defence reports for their town and keep red and green lists of character names, with the text copied from the game. Reports are encrypted, readable only by these office-holders, kept without any time limit, and are not part of your data export; the names cited are not linked to any account. If your character applies to become a customs officer, the Office also keeps that status, deleted with your character. See the updated privacy policy for details (sections 3 to 7 and the “Your data” page).',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // La Salle des gardes — l'auteur d'un bilan le corrige le jour du jeu même (validé le 24/11/2026, en ligne par front #162 le 24/11/2026). Une entrée propre à cette modification. « Substantielle » : elle change qui peut
    // modifier une donnée (jusqu'ici seuls le prévôt et le connétable corrigeaient un bilan déjà saisi) ; aucun nouveau traitement ni destinataire.
    // Ne s'envoie (`policy:notify`) qu'une fois le texte EN LIGNE — c'est le cas — et AVANT de livrer le code backend (feat/customs-author-corrects).
    '2026-11-24-correction-releve-du-jour' => [
        'date' => '2026-11-24',
        'summary' => [
            'fr' => "Dans la Salle des gardes, l'auteur d'un bilan peut désormais le corriger le jour du jeu même. Seuls le prévôt et le connétable corrigent le bilan d'un autre ou saisissent un jour passé.",
            'en' => 'In the Guardroom, the author of a report can now correct it on the game day itself. Only the Constable and the Sergeant correct someone else’s report or enter a past day.',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Réinitialisation du mot de passe (textes validés le 24/11/2026, en ligne par front #164 le 25/11/2026).
    // Une entrée propre à cette modification. NON substantielle (décision de Greg, 03 Q2) : aucun nouveau traitement ni destinataire — l'email de réinitialisation
    // est déjà annoncé au §3 — le texte PRÉCISE une conservation (jeton haché, 60 minutes, nettoyage quotidien). Trace de la décision : la commande refuse de
    // l'envoyer, aucun email aux comptes.
    '2026-11-25-reinitialisation-mot-de-passe' => [
        'date' => '2026-11-25',
        'summary' => [
            'fr' => 'La réinitialisation du mot de passe est détaillée : le jeton du lien reçu par email est conservé haché, 60 minutes au plus, puis effacé ; choisir un nouveau mot de passe vous déconnecte de tous vos appareils et un email vous prévient du changement.',
            'en' => 'Password reset is now detailed: the token of the link you receive by email is kept hashed for 60 minutes at most, then erased; choosing a new password signs you out of all your devices and an email warns you of the change.',
        ],
        'substantial' => false,
        'decided_by' => 'Greg',
    ],
    // Postes du conseil — l'attente du successeur (textes et plan validés par Greg le 27/11/2026 ; le texte passe AVANT le code).
    // « Substantielle » : les accès liés à un poste durent plus longtemps. Ne s'envoie (`policy:notify`) qu'une fois le texte EN LIGNE.
    '2026-11-27-attente-du-successeur' => [
        'date' => '2026-11-27',
        'summary' => [
            'fr' => "À la fin de son mandat, un conseiller reste désormais en poste tant qu'aucun successeur n'est connu de l'Office, pendant 30 jours au plus, et garde les accès liés à son poste. Il ne peut plus ajouter ni corriger un prix : les prix des mines se verrouillent au terme du mandat.",
            'en' => 'When their term ends, a councillor now stays in office as long as the Office knows no successor, for 30 days at most, and keeps the access that comes with their office. They can no longer add or correct a price: mine prices lock when the term ends.',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Historique des naissances (texte validé par Greg le 27/11/2026, mis en ligne le 28/11 ; le texte passe AVANT le code). « Substantielle » : de
    // nouvelles données sont enregistrées. Ne s'envoie (`policy:notify`) qu'une fois le texte EN LIGNE.
    '2026-11-28-historique-des-naissances' => [
        'date' => '2026-11-28',
        'summary' => [
            'fr' => "Un nouvel outil, le Livre des naissances, permet au bailli d'inscrire les naissances d'animaux de sa province, et de tenir le prix de leur nourriture dans « Mon bureau ». L'Office les conserve sans limite de durée, les naissances chiffrées, lisibles du bailli, du dirigeant et des anciens titulaires pour leur période ; elles ne figurent pas dans l'export de vos données. Consultez la politique de confidentialité mise à jour pour le détail.",
            'en' => 'A new tool, the Birth Register, lets the Sheriff record the births of animals in their province, and keep the price of their food in “My desk”. The Office keeps them with no time limit, births encrypted, readable by the Sheriff, the leader and former holders for their period; they are not part of your data export. See the updated privacy policy for details.',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Journal des suppressions de compte (§5). NON substantielle (décision de Greg, 11/12/2026) : une trace technique sans
    // adresse ni nom, même durée que les journaux techniques. Le texte passe AVANT le code ; la commande refuse de l'envoyer.
    '2026-12-11-journal-des-suppressions' => [
        'date' => '2026-12-11',
        'summary' => [
            'fr' => 'La durée de conservation du journal des suppressions de compte est précisée : il garde le numéro interne du compte, la date et la voie de suppression, sans adresse ni nom, pendant 180 jours.',
            'en' => 'The retention of the account deletion log is now stated: it keeps the internal account number, the date and the deletion path, with no address or name, for 180 days.',
        ],
        'substantial' => false,
        'decided_by' => 'Greg',
    ],
    // Grille des lots : réouverture limitée (§ Animation). NON substantielle (décision de Greg, 11/12/2026) : une précision sur une
    // réouverture déjà possible, aucune donnée nouvelle. Le texte passe AVANT le code ; la commande refuse de l'envoyer.
    '2026-12-11-reouverture-grille-des-lots' => [
        'date' => '2026-12-11',
        'summary' => [
            'fr' => "Pour une Grille des lots créée avec un compte, la réouverture d'une grille close n'est possible que si le tirage a eu lieu et tant que vous n'avez pas créé de grille plus récente ; sa page publique ne montre alors que les lots attribués. Pour une grille créée sans compte, la clôture reste définitive et révèle tous les lots.",
            'en' => 'For a Prize Grid created with an account, reopening a closed grid is only possible if the draw has taken place and as long as you have not created a more recent grid; its public page then only shows the assigned prizes. For a grid created without an account, closing remains final and reveals all prizes.',
        ],
        'substantial' => false,
        'decided_by' => 'Greg',
    ],
    // Journal d'administration (§3, §4, §6). NON substantielle (décision de Greg, 14/12/2026) : le texte dit ce que l'administrateur
    // voit (qui, où, quand, jamais le contenu) et rattrape les lignes déjà en production depuis le premier lot du journal. « Statistiques
    // agrégées » sort du §4 parce que le journal mesure l'utilisation, compte par compte. Le texte passe AVANT le code ; la commande
    // refuse de l'envoyer.
    '2026-12-14-journal-d-administration' => [
        'date' => '2026-12-14',
        'summary' => [
            'fr' => "La politique décrit le journal d'administration : pour mesurer l'utilisation du site, l'administrateur voit qui a fait une action avec un compte, où et quand, sans jamais en voir le contenu (inventaires, bilans, listes, naissances). Ce texte décrit aussi des lignes que le journal montrait déjà, comme une inscription au Registre des stocks ou une naissance déclarée. La mention des « statistiques agrégées » est retirée de la section 4 : l'utilisation du site est mesurée par ce journal, qui nomme l'auteur de chaque action. Les données personnelles ne servent toujours à aucune fin commerciale, publicitaire ou de profilage.",
            'en' => 'The policy now describes the administration log: to measure how the site is used, the site administrator sees who performed an action with an account, where and when, without ever seeing its content (inventories, reports, lists, births). This text also covers lines the log already showed, such as a record in the Stock Register or a declared birth. The mention of "aggregate statistics" is removed from section 4: the use of the site is measured through this log, which names the author of each action. Personal data is still not used for any commercial, advertising or profiling purpose.',
        ],
        'substantial' => false,
        'decided_by' => 'Greg',
    ],
    // Salle des gardes (§6) : le prévôt et le connétable ne remontent plus qu'à la veille. NON substantielle (décision de Greg, 14/12/2026) :
    // un accès réduit, aucune donnée nouvelle ; la commande refuse de l'envoyer.
    '2026-12-14-prevot-connetable-la-veille' => [
        'date' => '2026-12-14',
        'summary' => [
            'fr' => "Dans la Salle des gardes, le prévôt et le connétable ne saisissent ou ne corrigent plus un bilan que pour le jour du jeu même ou la veille, jamais plus loin (jusqu'ici : un jour passé, sans précision).",
            'en' => 'In the Guardroom, the Constable and the Sergeant now enter or correct a report only for the game day itself or the day before, never further back (until now: a past day, with no further detail).',
        ],
        'substantial' => false,
        'decided_by' => 'Greg',
    ],
    // Réserves du Bilan des stocks (§3, §5, §6 et « Vos données »). SUBSTANTIELLE (décision de Greg, 16/12/2026) : une donnée nouvelle est
    // conservée. Résumé validé par Greg au mot près. Le texte passe AVANT le code ; l'e-mail part une fois les deux en ligne.
    '2026-12-16-reserves-bilan-des-stocks' => [
        'date' => '2026-12-16',
        'summary' => [
            'fr' => "Le Bilan des stocks permet désormais, avec un compte, de mettre des quantités de côté dans des « réserves ». L'Office en conserve le nom, les objets et les quantités, chiffrés. Vos réserves personnelles ne sont lisibles que de vous et sont supprimées avec votre personnage ; celles d'une ville sont lisibles du maire, celles d'une province du commissaire au commerce et du dirigeant, et elles restent au poste. Le Registre des stocks garde, avec chaque inscription, les réserves actives ce jour-là, ou celles que vous indiquez pour une date passée.",
            'en' => "With an account, the Stock Report now lets you set quantities aside in “reserves”. The Office keeps their name, items and quantities, encrypted. Your personal reserves can be read only by you and are deleted with your character; a city's can be read by its mayor, a province's by its Trade Minister and its leader, and they stay with the office. With each entry, the Stock Registry keeps the reserves active that day, or those you enter for a past date.",
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
    // Bilan financier et Registre financier (§3, §4, §5, §6 et « Vos données »). SUBSTANTIELLE (décision de Greg, 17/12/2026, Q8 de
    // l'échange module-finances) : une donnée nouvelle est conservée. Résumé validé par Greg au mot près. Le texte passe AVANT le code ;
    // l'e-mail part une fois les deux en ligne.
    '2026-12-17-registre-financier' => [
        'date' => '2026-12-17',
        'summary' => [
            'fr' => "Un nouvel outil, le Bilan financier, remet en ordre les comptes d'un jour du bureau du bailli ; sans compte, rien n'est enregistré. Avec un compte, le bailli pourra inscrire ces comptes au Registre financier : l'Office conserve sans limite de durée, chiffrés, les comptes du jour, leurs totaux, la trésorerie et, s'il a été collé, le cheptel ; jamais le texte collé ni les « Derniers événements », qui contiennent des noms de joueurs. Ils sont lisibles du bailli, du dirigeant et des anciens titulaires pour leur période ; ils ne figurent pas dans l'export de vos données. Consultez la politique de confidentialité mise à jour pour le détail.",
            'en' => 'A new tool, the Financial Report, puts back in order a day\'s accounts from the Sheriff\'s office; without an account, nothing is recorded. With an account, the Sheriff will be able to record these accounts in the Financial Register: the Office keeps with no time limit, encrypted, the day\'s accounts, their totals, the treasury and, if it was pasted, the livestock; never the pasted text nor the “Recent events”, which contain player names. They can be read by the Sheriff, the leader and former holders for their period; they are not part of your data export. See the updated privacy policy for details.',
        ],
        'substantial' => true,
        'decided_by' => 'Greg',
    ],
];
