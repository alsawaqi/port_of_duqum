<?php

namespace App\Libraries;

/** One-use, session-scoped challenges for the two public registration forms. */
final class Gate_pass_captcha
{
    private const SESSION_KEY = 'gate_pass_registration_challenges';
    private const LIFETIME = 600;
    private const SAMPLE_RATE = 8000;
    private const VOICES = 4;

    private function live(): array
    {
        $entries = session()->get(self::SESSION_KEY) ?? [];
        return array_filter($entries, static fn($entry) => $entry['until'] > time());
    }

    public function issue(string $purpose = 'gate_pass'): array
    {
        $entries = array_slice($this->live(), -4, null, true);
        $id = bin2hex(random_bytes(16));
        $digits = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $entries[$id] = [
            'purpose' => $purpose,
            'answer' => $digits,
            'until' => time() + self::LIFETIME,
            'voice_seed' => bin2hex(random_bytes(16)),
        ];
        session()->set(self::SESSION_KEY, $entries);
        return ['id' => $id, 'image' => $this->image($digits), 'audio' => get_uri('guest_gate_pass/captcha_audio/' . $id)];
    }

    public function verify(string $id, string $answer, string $purpose = 'gate_pass'): ?string
    {
        $entries = $this->live();
        $entry = $entries[$id] ?? null;
        unset($entries[$id]);
        session()->set(self::SESSION_KEY, $entries);
        // Challenges issued before the vendor rollout belonged to Gate Pass.
        if (!$entry || ($entry['purpose'] ?? 'gate_pass') !== $purpose) {
            return 'gp_captcha_expired';
        }
        $answer = strtr(trim($answer), ['٠'=>'0', '١'=>'1', '٢'=>'2', '٣'=>'3', '٤'=>'4', '٥'=>'5', '٦'=>'6', '٧'=>'7', '٨'=>'8', '٩'=>'9']);
        return hash_equals($entry['answer'], $answer) ? null : 'gp_captcha_incorrect';
    }

    private function image(string $digits): ?string
    {
        // The spoken version also works on PHP installations without GD.
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        $image = imagecreatetruecolor(196, 58);
        $background = imagecolorallocate($image, 247, 250, 249);
        imagefill($image, 0, 0, $background);
        for ($i = 0; $i < 12; $i++) {
            $line = imagecolorallocate($image, random_int(145, 205), random_int(170, 210), random_int(170, 210));
            imageline($image, random_int(0, 195), random_int(0, 57), random_int(0, 195), random_int(0, 57), $line);
        }
        foreach (str_split($digits) as $index => $digit) {
            $glyph = imagecreatetruecolor(13, 18);
            imagefill($glyph, 0, 0, $background);
            imagechar($glyph, 5, 2, 0, $digit, imagecolorallocate($glyph, 15, 48, 65));
            $glyph = imagerotate($glyph, random_int(-15, 15), $background);
            imagecolortransparent($glyph, $background);
            imagecopyresampled($image, $glyph, $index * 31 + 3, random_int(3, 11), 0, 0,
                31, 42, imagesx($glyph), imagesy($glyph));
        }
        ob_start();
        imagepng($image);
        return 'data:image/png;base64,' . base64_encode(ob_get_clean());
    }

    public function audio(string $id): ?string
    {
        $entry = $this->live()[$id] ?? null;
        if (!$entry) {
            return null;
        }
        // Four voices, each with digits 0–9 in one-second unsigned 8-bit PCM slots.
        $samples = file_get_contents(APPPATH . 'Resources/gate_pass_digits.pcm');
        if ($samples === false || strlen($samples) !== self::VOICES * 10 * self::SAMPLE_RATE) {
            return null;
        }
        $pcm = '';
        foreach (str_split($entry['answer']) as $index => $digit) {
            // Bind a rendition to this challenge so replay remains intelligible and consistent.
            $shape = hash_hmac('sha256', (string)$index, $entry['voice_seed'], true);
            $slot = (ord($shape[0]) % self::VOICES) * 10 + (int)$digit;
            $clip = rtrim(substr($samples, $slot * self::SAMPLE_RATE, self::SAMPLE_RATE), "\x80");
            $pcm .= str_repeat("\x80", 1000 + ord($shape[1]) * 7) . $this->speak($clip, $shape);
        }
        return 'RIFF' . pack('V', 36 + strlen($pcm)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, self::SAMPLE_RATE, self::SAMPLE_RATE, 1, 8)
            . 'data' . pack('V', strlen($pcm)) . $pcm;
    }

    private function speak(string $clip, string $shape): string
    {
        $length = strlen($clip) - 1;
        if ($length < 1) {
            return '';
        }
        $startRate = 0.88 + ord($shape[2]) / 1024;
        $endRate = 0.88 + ord($shape[3]) / 1024;
        $gain = 0.8 + ord($shape[4]) / 1024;
        // Vary the pace within each word and keep the masking noise quiet for intelligibility.
        $maxFrames = (int)ceil($length / min($startRate, $endRate)) + 1;
        $background = hash_hkdf('sha256', $shape, intdiv($maxFrames, 4) + 1, 'speech background');
        $pcm = '';
        $position = 0.0;
        for ($frame = 0; $position < $length; $frame++) {
            $i = (int)$position;
            $sample = ord($clip[$i]) + ($position - $i) * (ord($clip[$i + 1]) - ord($clip[$i]));
            $noise = (ord($background[intdiv($frame, 4)]) - 128) * 0.025;
            $pcm .= chr((int)round(128 + ($sample - 128) * $gain + $noise));
            $position += $startRate + ($endRate - $startRate) * ($position / $length);
        }
        return $pcm;
    }
}
