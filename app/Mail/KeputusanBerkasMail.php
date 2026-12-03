<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email ke pelamar: berkas lamaran diterima (lolos verifikasi) atau ditolak. Isi dibuat App\Support\PemberitahuanPelamar::pesan(). */
class KeputusanBerkasMail extends Mailable
{
    /** @param list<string> $paragraf */
    public function __construct(
        public string $judul,
        public string $nama,
        public array $paragraf,
        public ?string $tautan = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->judul);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.keputusan-berkas');
    }
}
