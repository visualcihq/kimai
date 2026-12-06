<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\VisualCI;

use App\Configuration\LocaleService;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\InvoiceTemplate;
use App\Entity\Project;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Invoice\Calculator\DefaultCalculator;
use App\Invoice\DefaultInvoiceFormatter;
use App\Invoice\InvoiceModel;
use App\Invoice\NumberGenerator\DateNumberGenerator;
use App\Invoice\Renderer\PdfRenderer;
use App\Model\InvoiceDocument;
use App\Pdf\MPdfConverter;
use App\Repository\InvoiceRepository;
use App\Repository\Query\InvoiceQuery;
use App\Tests\Mocks\FileHelperFactory;
use App\Tests\Mocks\InvoiceModelFactoryFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Renders the invoice PDF templates that ship with Kimai and saves them to
 * VISUALCI_OUT (skipped when it isn't set), so VisualCI can compare every page with the approved version.
 */
#[Group('visualci')]
class InvoicePdfTest extends KernelTestCase
{
    private const TEMPLATES = ['default.pdf.twig', 'service-date.pdf.twig'];
    private const LANGUAGES = ['en', 'de', 'fr', 'es', 'it'];

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function getInvoices(): iterable
    {
        foreach (self::TEMPLATES as $template) {
            foreach (self::LANGUAGES as $language) {
                foreach (['one-project', 'two-projects'] as $variant) {
                    yield str_replace('.pdf.twig', '', $template) . '-' . $variant . '-' . $language => [$template, $language, $variant];
                }
            }
        }
    }

    #[DataProvider('getInvoices')]
    public function testInvoice(string $template, string $language, string $variant): void
    {
        $out = getenv('VISUALCI_OUT');
        if ($out === false || $out === '') {
            self::markTestSkipped('Set VISUALCI_OUT to save the invoice PDFs for VisualCI');
        }

        $kernel = self::bootKernel();
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');
        /** @var RequestStack $stack */
        $stack = self::getContainer()->get('request_stack');
        /** @var string $cacheDir */
        $cacheDir = $kernel->getContainer()->getParameter('kernel.cache_dir');

        $request = new Request();
        $request->setLocale($language);
        $stack->push($request);

        $templatePath = __DIR__ . '/../../templates/invoice/renderer/';
        /** @var FilesystemLoader $loader */
        $loader = $twig->getLoader();
        $loader->addPath($templatePath, 'invoice');

        $sut = new PdfRenderer($twig, new MPdfConverter((new FileHelperFactory($this))->create(), $cacheDir));
        $document = new InvoiceDocument(new \SplFileInfo($templatePath . $template));
        $response = $sut->render($document, $this->getModel($language, $variant === 'two-projects'));

        self::assertEquals('application/pdf', $response->headers->get('Content-Type'));

        if (!is_dir($out)) {
            mkdir($out, 0777, true);
        }
        $name = str_replace('.pdf.twig', '', $template) . '-' . $variant . '-' . $language . '.pdf';
        file_put_contents($out . '/' . $name, $response->getContent());
    }

    private function getModel(string $language, bool $twoProjects): InvoiceModel
    {
        $settings = [];
        foreach (self::LANGUAGES as $lang) {
            $settings[$lang] = ['date' => 'dd.MM.yy', 'time' => 'HH:mm', 'rtl' => false, 'translation' => true];
        }
        $settings['en']['date'] = 'MM/dd/yy';
        $formatter = new DefaultInvoiceFormatter(new LocaleService($settings), $language);

        $user = new User();
        $user->setUserIdentifier('susan');
        $user->setAlias('Susan Miller');
        $user->setEmail('susan@example.com');

        $customer = new Customer('Northwind Studio');
        $customer->setCompany('Northwind Studio GmbH');
        $customer->setNumber('C-1042');
        $customer->setAddress("Hauptstraße 12\n10115 Berlin");
        $customer->setCountry('DE');
        $customer->setCurrency('EUR');
        $customer->setVatId('DE123456789');
        $customer->setInvoiceText('Thank you for working with us. Please quote the invoice number with your payment.');

        $template = new InvoiceTemplate();
        $template->setName('Invoice');
        $template->setTitle('Invoice');
        $template->setCompany('Example Consulting Ltd');
        $template->setAddress("12 Example Road\nLondon N1 7AA\nUnited Kingdom");
        $template->setVatId('GB987654321');
        $template->setContact("Phone: +44 20 7946 0000\nEmail: billing@example.com");
        $template->setPaymentTerms('Payable within 14 days of the invoice date.');
        $template->setPaymentDetails("Bank: Example Bank\nIBAN: GB00 EXMP 0000 0000 0000 00\nBIC: EXMPGB2L");
        $template->setDueDays(14);
        $template->setVat(19);
        $template->setLanguage($language);
        $issuer = new Customer('Example Consulting');
        $issuer->setCompany('Example Consulting Ltd');
        $issuer->setAddress("12 Example Road\nLondon N1 7AA");
        $issuer->setCountry('GB');
        $issuer->setCurrency('EUR');
        $issuer->setVatId('GB987654321');
        $issuer->setPhone('+44 20 7946 0000');
        $issuer->setEmail('billing@example.com');
        $issuer->setHomepage('https://example.com');
        $template->setCustomer($issuer);

        $id = new \ReflectionProperty(Project::class, 'id');
        $project = new Project();
        $id->setValue($project, 1);
        $project->setName('Website relaunch');
        $project->setCustomer($customer);
        $project->setOrderNumber('PO-2026-118');
        $project->setInvoiceText('Phase 2: design and front-end build.');

        $project2 = new Project();
        $id->setValue($project2, 2);
        $project2->setName('Support retainer');
        $project2->setCustomer($customer);
        $project2->setOrderNumber('PO-2026-120');

        $activityId = new \ReflectionProperty(Activity::class, 'id');
        $design = new Activity();
        $activityId->setValue($design, 1);
        $design->setName('Design');
        $build = new Activity();
        $activityId->setValue($build, 2);
        $build->setName('Development');
        $support = new Activity();
        $activityId->setValue($support, 3);
        $support->setName('Support');

        $entries = [];
        $rows = [
            ['2026-04-02 09:00', 4.5, 95.0, $project, $design, 'Wireframes for the product pages'],
            ['2026-04-03 09:30', 6.0, 95.0, $project, $design, 'Visual design, home page and navigation'],
            ['2026-04-08 10:00', 7.25, 110.0, $project, $build, 'Templates for the product pages'],
            ['2026-04-09 08:45', 5.5, 110.0, $project, $build, "Contact form and validation\nAccessibility fixes"],
            ['2026-04-15 13:00', 3.0, 110.0, $project, $build, 'Cross-browser testing'],
        ];
        if ($twoProjects) {
            $rows[] = ['2026-04-21 14:00', 1.5, 80.0, $project2, $support, 'Monthly updates and backups'];
            $rows[] = ['2026-05-04 09:00', 2.0, 80.0, $project2, $support, 'Fixed the newsletter sign-up'];
        }
        foreach ($rows as [$begin, $hours, $hourlyRate, $p, $a, $description]) {
            $start = new \DateTime($begin);
            $end = (clone $start)->modify('+' . (int) round($hours * 3600) . ' seconds');
            $timesheet = new Timesheet();
            $timesheet->setUser($user);
            $timesheet->setProject($p);
            $timesheet->setActivity($a);
            $timesheet->setBegin($start);
            $timesheet->setEnd($end);
            $timesheet->setDuration((int) round($hours * 3600));
            $timesheet->setHourlyRate($hourlyRate);
            $timesheet->setRate(round($hours * $hourlyRate, 2));
            $timesheet->setDescription($description);
            $entries[] = $timesheet;
        }

        $query = new InvoiceQuery();
        $query->setBegin(new \DateTime('2026-04-01 00:00:00'));
        $query->setEnd(new \DateTime($twoProjects ? '2026-05-31 23:59:59' : '2026-04-30 23:59:59'));
        $query->addProject($project);
        if ($twoProjects) {
            $query->addProject($project2);
        }

        $model = (new InvoiceModelFactoryFactory($this))->create()->createModel($formatter, $customer, $template, $query);
        $model->setInvoiceDate(new \DateTime('2026-06-02 10:00:00'));
        $model->addEntries($entries);
        $model->setUser($user);

        $calculator = new DefaultCalculator();
        $calculator->setModel($model);
        $model->setCalculator($calculator);

        $repository = $this->createMock(InvoiceRepository::class);
        $repository->method('hasInvoice')->willReturn(false);
        $numberGenerator = new DateNumberGenerator($repository);
        $numberGenerator->setModel($model);
        $model->setNumberGenerator($numberGenerator);

        return $model;
    }
}
