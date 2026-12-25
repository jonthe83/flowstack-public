// Jordtagsmätprotokoll: bygger PDF:en i webbläsaren med jsPDF. Inga anrop, ingen data lämnar sidan.
// Logiken är oförändrad från originalet; enda ändring: bilden som inte kan laddas ger en textrad i stället för att hänga sig.
// Mjuk navigering (shell.js) kör skriptet bara en gång: lyssna på dokumentet, en gång, och agera bara på formuläret.
if (!window.__flowJordtagBound) {
window.__flowJordtagBound = true;
document.addEventListener('submit', async function(e) {
    if (!e.target || e.target.id !== 'protocolForm') return;
    e.preventDefault();

    const adress = document.getElementById('adress').value;
    const matvarde = document.getElementById('matvarde').value;
    const installator = document.getElementById('installator').value;
    const idag = new Date().toISOString().split('T')[0];

    const { jsPDF } = window.jspdf;
    const doc = new jsPDF();

    // Rubrik
    doc.setFontSize(18);
    doc.text("Jordtagsmätprotokoll med enlinjeschema", 105, 20, { align: "center" });

    doc.setFontSize(12);
    let y = 45;

    // Information
    doc.text(`Anläggning / Adress:`, 20, y);
    doc.text(adress, 85, y); y += 10;

    doc.text(`Datum:`, 20, y);
    doc.text(idag, 85, y); y += 10;

    doc.text(`Mätvärde i ohm:`, 20, y);
    doc.text(matvarde, 85, y); y += 10;

    doc.text(`Utförare / Installatör:`, 20, y);
    doc.text(installator, 85, y); y += 10;

    doc.text(`Jordtagstyp:`, 20, y);
    doc.text("Djupjord", 85, y); y += 10;

    doc.text(`Mätmetod:`, 20, y);
    doc.text("Bryggmetod enl. EBR U303", 85, y); y += 10;

    doc.text(`Mätinstrument:`, 20, y);
    doc.text("Metrel mi 3152", 85, y); y += 10;

    doc.text(`Godkänt:`, 20, y);
    doc.text("Ja  (Krav: max 100 ohm )", 85, y); y += 15;

    // Väder
    doc.text("Väderförhållanden och markförhållanden:", 20, y);
    y += 8;
    doc.text("Normalt för årstiden, inget extremt eller på annat sätt anmärkningsvärt.", 20, y, { maxWidth: 170 });
    y += 22;

    // Lägg till bild (inbäddad i sidan som data-URL)
    try {
        const img = new Image();
        img.src = document.getElementById('schemaImg').src;

        await new Promise((resolve, reject) => {
            img.onload = () => {
                doc.addImage(img, 'JPEG', 20, y, 170, 95);
                resolve();
            };
            img.onerror = reject;
        });
    } catch (error) {
        doc.text("(Enlinjeschema kunde inte laddas in)", 20, y + 20);
    }

    // Spara
    doc.save(`Jordtagsmätprotokoll_${adress.replace(/[^a-zA-Z0-9]/g, '_')}.pdf`);
});
}
