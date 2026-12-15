<?php
/**
 * StudentProgress Factory.
 *
 * @package TutorLMSMigrationTool
 * @author Themeum <support@themeum.com>
 * @link https://themeum.com
 * @since 2.3.0
 */

namespace Themeum\TutorLMSMigrationTool\Factories;

use InvalidArgumentException;
use Themeum\TutorLMSMigrationTool\Interfaces\StudentProgress as StudentProgressInterface;
use Themeum\TutorLMSMigrationTool\LDMigration\StudentProgress as LDStudentProgress;
use Themeum\TutorLMSMigrationTool\LIFMigration\StudentProgress as LIFStudentProgress;
use Themeum\TutorLMSMigrationTool\LPMigration\StudentProgress as LPStudentProgress;
use Themeum\TutorLMSMigrationTool\MasteriyoMigration\StudentProgress as MasteriyoStudentProgress;
use Themeum\TutorLMSMigrationTool\MigrationTypes;
use Themeum\TutorLMSMigrationTool\SenseiMigration\StudentProgress as SenseiStudentProgress;

/**
 * Creates student progress objects based on migration type.
 */
abstract class StudentProgressFactory {

	/**
	 * Creates student progress objects based on migration type
	 *
	 * @since 2.3.0
	 * @since 2.5.0 Added LearnPress student progress migration.
	 * @since 2.6.0 Added LifterLMS student progress migration.
	 *
	 * @param string $migration_type Type of migration.
	 *
	 * @throws InvalidArgumentException If invalid migration type provided.
	 *
	 * @return StudentProgressInterface Student progress object for the specified type
	 */
	public static function create( $migration_type ): StudentProgressInterface {
		switch ( $migration_type ) {
			case MigrationTypes::LD_TO_TUTOR:
				return new LDStudentProgress();
			case MigrationTypes::LP_TO_TUTOR:
				return new LPStudentProgress();
			case MigrationTypes::LIF_TO_TUTOR:
				return new LIFStudentProgress();
			case MigrationTypes::SENSEI_TO_TUTOR:
				return new SenseiStudentProgress();
			case MigrationTypes::MASTERIYO_TO_TUTOR:
				return new MasteriyoStudentProgress();
			default:
				break;
		}

		throw new InvalidArgumentException( esc_html__( 'Invalid argument passed', 'tutor-lms-migration-tool' ) );
	}
}
