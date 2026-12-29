<?php

namespace App\Support;

/**
 * Malay for the staff import's row notes and result message.
 *
 * The import keeps its notes in English in the session report, because the Staff load
 * screen sorts and counts rows by that wording ("not …", "Pay details set up"). The
 * screen and the result toast show the Malay from here when the screen is in BM.
 */
final class StaffImportText
{
    /** @var array<string, string> English pattern => Malay replacement */
    private const PATTERNS = [
        '/^Name is required\.$/i' => 'Nama wajib diisi.',
        '/^Invalid email\.$/i' => 'E-mel tidak sah.',
        '/^Invalid date of birth \(use YYYY-MM-DD\)\.$/i' => 'Tarikh lahir tidak sah (guna YYYY-MM-DD).',
        '/^Invalid joined date \(use YYYY-MM-DD\)\.$/i' => 'Tarikh mula kerja tidak sah (guna YYYY-MM-DD).',
        '/^Last_working_day needs status resigned and a date as YYYY-MM-DD\.$/i' => 'last_working_day perlukan status resigned dan tarikh YYYY-MM-DD.',
        '/^(.+) still works here\. Record their resignation on their profile instead\.$/' => '$1 masih bekerja di sini. Rekodkan peletakan jawatan pada profil mereka.',
        '/^Email already used by another staff member\.$/i' => 'E-mel sudah digunakan oleh staf lain.',
        '/^Pay details not saved: only HR or management can set pay\.$/' => 'Butiran gaji tidak disimpan: hanya HR atau pengurusan boleh menetapkan gaji.',
        '/^Bank "(.*)" not recognised, so payroll still needs it picked on their profile\.$/' => 'Bank "$1" tidak dikenali, jadi bank perlu dipilih pada profil mereka untuk gaji.',
        '/^Status not changed: a resigned person returns only through Progression > Rehire\.$/' => 'Status tidak diubah: staf yang sudah berhenti hanya kembali melalui Kemajuan Kerjaya > Ambil Semula.',
        '/^Status not changed to resigned: record the resignation on their profile\.$/' => 'Status tidak diubah kepada berhenti: rekodkan peletakan jawatan pada profil mereka.',
        '/^Pay details set up\.$/' => 'Butiran gaji disediakan.',
        '/^Pay details updated\.$/' => 'Butiran gaji dikemas kini.',
        '/^Added to the archive as a leaver\.$/' => 'Ditambah ke arkib sebagai staf yang sudah berhenti.',
        '/^Stopped at (\d+) rows\.$/' => 'Berhenti pada $1 baris.',
        '/^Could not read the uploaded file\.$/' => 'Fail yang dimuat naik tidak dapat dibaca.',
        '/^The file is empty\.$/' => 'Fail itu kosong.',
    ];

    /** One note or error line in Malay; a line it does not know is returned as it is. */
    public static function ms(string $english): string
    {
        $prefix = '';
        if (preg_match('/^Row (\d+): (.*)$/s', $english, $m) === 1) {
            $prefix = 'Baris '.$m[1].': ';
            $english = ucfirst($m[2]);
        }

        foreach (self::PATTERNS as $pattern => $malay) {
            if (preg_match($pattern, $english) === 1) {
                return $prefix.preg_replace($pattern, $malay, $english);
            }
        }

        return $prefix.$english;
    }

    /**
     * The import's result toast in Malay, from the same counts as CsvImport::summary().
     *
     * @param  array<int, string>  $errors
     */
    public static function summary(int $created, int $updated, int $linked, array $errors): string
    {
        $msg = "$created staf diimport.";
        if ($updated > 0) {
            $msg .= " $updated dikemas kini.";
        }
        if ($linked > 0) {
            $msg .= " $linked hubungan lapor ditetapkan.";
        }
        if ($errors !== []) {
            $msg .= ' '.count($errors).' baris dilangkau: '.implode(' ', array_map(self::ms(...), array_slice($errors, 0, 5)));
        }

        return $msg;
    }
}
