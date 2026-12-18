<?php // app/migrations/077_legal_pages_generic.php
return new class extends Kip\Migrations\Migration {
    // The exact text migrations 037 and 036 seeded. A page is upgraded only
    // when its body still equals one of these, so operator edits (even one
    // changed sentence) are never overwritten. Frozen history: do not edit.
    public const OLD_DMCA = <<<'TXT'
Copyright notice and takedown policy.

This archive respects copyright. If you believe a work hosted here infringes your copyright, send a notice to this archive's operator (the contact address below) including: identification of the copyrighted work, the URL of the infringing work here, your contact information, a statement of good-faith belief that the use is unauthorized, a statement under penalty of perjury that the information is accurate and you are the owner or authorized to act, and your signature.

OPERATOR CONTACT: [fill in the operator's designated agent address through Admin, Pages, dmca]

We remove or disable access to material identified in a compliant notice, notify the uploader, and forward counter-notices per 17 U.S.C. 512(g). Accounts accruing three sustained notices are terminated. Uploaders confirm they hold the rights to what they post; works must be the uploader's own or clearly noncommercial transformative fan work of the source material.
TXT;
    public const OLD_POLICY = <<<'TXT'
This archive hosts original fiction and fanfiction for a general readership.

No works whose primary purpose is sexual gratification. Romance is welcome, including mature romance behind the content gate, but material written to arouse is out of scope for this archive and will be removed through the validation queue and reports.
TXT;

    public function up(Kip\Database $db): void
    {
        $db->query("UPDATE pages SET body = ? WHERE slug = 'dmca' AND body = ?",
            [self::dmca(), self::OLD_DMCA]);
        $db->query("UPDATE pages SET body = ? WHERE slug = 'content-policy' AND body = ?",
            [self::policy(), self::OLD_POLICY]);
    }

    public function down(Kip\Database $db): void
    {
        // Frozen history: operators who want the old text edit the page. No-op on purpose.
    }

    /** Bracketed tokens are filled by the operator under Admin, Pages:
     *  [OPERATOR NAME], [DESIGNATED AGENT NAME], [STREET ADDRESS], [PHONE],
     *  [DMCA EMAIL]. */
    private static function dmca(): string
    {
        return <<<'TXT'
Copyright notice and takedown policy.

This archive responds to notices of claimed copyright infringement under the Digital Millennium Copyright Act, 17 U.S.C. 512. Members own what they post; we host it at their direction.

**Designated agent.** Send notices to: [DESIGNATED AGENT NAME], Designated Agent, [OPERATOR NAME], [STREET ADDRESS]. Phone: [PHONE]. Email: [DMCA EMAIL].

**A notice must include:** (1) your physical or electronic signature, as the copyright owner or someone authorized to act for the owner; (2) the copyrighted work you say is infringed; (3) the URL of the material you say infringes; (4) your address, phone number, and email; (5) a statement that you believe in good faith the use is not authorized by the owner, its agent, or the law; and (6) a statement that the information is accurate and, under penalty of perjury, that you are authorized to act. We may reject a notice that leaves these out.

**What happens next.** We remove or disable access to the material and notify the member who posted it, and we may send that member a copy of your notice, including your contact details.

**Counter-notice.** If your material was removed by mistake or misidentification, send a written counter-notice to the address above with: your signature; the removed material and where it was; a statement, under penalty of perjury, that you believe in good faith it was removed by mistake or misidentification; your name, address, and phone number; and your consent to the jurisdiction of the federal district court for your address (or, if you are outside the United States, any district where [OPERATOR NAME] can be found) and to accept service from the person who sent the notice. We send the counter-notice to the complainant. We restore the material no sooner than ten and no later than fourteen business days after we receive the counter-notice, unless our designated agent first receives notice that the complainant has filed a court action against the member who posted it.

**False claims.** Under 17 U.S.C. 512(f), anyone who knowingly and materially misrepresents that material is infringing, or that it was removed by mistake, can be liable for damages, including costs and attorney's fees.

**Repeat infringers.** We close the accounts of members who repeatedly infringe. An account with three sustained notices is closed, and we may close one sooner in appropriate cases. A notice is sustained if the member does not send a counter-notice within 10 business days of our notifying them.

**Intimate images posted without consent (Take It Down).** If an intimate image of you, including a computer-generated one, is posted here without your consent, you or a person authorized to act for you can use [the takedown form](/takedown). Give the address (URL) of the image, your signature (typed is fine), a short statement that you believe in good faith it was posted without your consent, and how to reach you. The image is suspended and hidden from the public as soon as the form is sent, and a moderator then reviews it. If the form does not work for you, email [DMCA EMAIL] with the subject "Take It Down" and the same details, and we remove the image within 48 hours of a valid request. We make reasonable efforts to remove known identical copies. We can only act on what is hosted here; an image on another site has to be reported to that site.
TXT;
    }

    /** Placeholder: [CONTACT EMAIL]. */
    private static function policy(): string
    {
        return <<<'TXT'
Content policy. Last updated 2026-12-17.

This is the standard for every work, chapter, image, review, comment, message, and profile on this archive, and it is part of the Terms of Use. We may remove anything that does not meet it, or that we judge puts the archive or its members at legal or safety risk.

**What belongs here.** Original fiction and noncommercial fan works. Romance is welcome, including mature romance behind the content gate. The standard is a bookstore shelf.

**Rate your work honestly.** Authors set the rating, tags, and content warnings, and mature or restricted material has to be marked as such. We may change a rating or move a work behind the gate. The gate does not make prohibited content allowed.

**Not allowed:**
1. Works whose primary purpose is sexual gratification.
2. Sexual content involving anyone under 18, whether a real person or a character.
3. Intimate images of a real person posted without their consent, including AI-generated ones.
4. Anything unlawful, or that helps someone break the law, including selling illegal goods or services, fraud, phishing, spam, and malware.
5. Threats, harassment, stalking, doxxing (posting someone's private information), and content that promotes violence or hatred against people because of who they are.
6. Content that gives real instructions for serious harm, or that glorifies real terrorism or real mass violence.
7. Work you did not write and have no right to post. Fan works must be noncommercial and carry no payment links or sales.
8. Images you do not have the rights to.
9. Impersonation, ban evasion, false reports, and automated posting or scraping.

**Reports.** Write to [CONTACT EMAIL], or use the report feature where the site offers one. Copyright claims and requests about intimate images go to the address on the [copyright page](/dmca).

**What we may do.** Depending on the case: ask for a fix, change a rating, move a work behind the gate, remove a work, suspend or close an account, and tell the authorities where the law requires or allows it. We may close an account without warning, and without an export window, for sexual content involving minors or other illegal content. You can appeal a removal or closure by email.

**Limits.** We do not review everything posted, and are not required to. A work still being up is not our approval of it.
TXT;
    }
};
